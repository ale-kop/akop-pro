<?php

namespace App\Actions\Auth;

use App\Jobs\SendAccessNotice;
use App\Models\User;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * A second factor over WhatsApp, run **inbound**: the screen shows a code and
 * the person sends it to AKOP Pro's number from their own handset.
 *
 * The direction is the entire design, and it buys three things at once.
 *
 * **It costs nothing, permanently.** An outbound one-time password is an
 * AUTHENTICATION template, billed on every attempt — every mistyped code, every
 * abandoned login. This has no outbound leg at all: the browser is polling, and
 * the screen advancing *is* the confirmation. That is why it stays free past
 * 2026-10-01, when Meta starts charging for free-form messages inside the 24h
 * window. Not because the window is free — it stops being — but because nothing
 * is ever sent.
 *
 * **It needs no Meta approval**, so it can ship and change without a
 * submission, and it does not force `WhatsAppCategory::Authentication` into
 * existence — a category this codebase leaves out on purpose, so that a send
 * which somehow became one lands unpriced and visible rather than priced by a
 * number nobody checked.
 *
 * **Possession is proved by the message existing**, and by where it came from.
 * The code alone is not enough: it has to arrive from the handset already
 * paired to that account, which is what stops somebody who can *see* the login
 * screen (over a shoulder, on a shared machine) from completing it out of band.
 *
 * The columns are separate from the `whatsapp_pairing_*` pair rather than
 * reused. Pairing asks "is this handset yours"; this asks "are you at it right
 * now" — and one live code answering both would mean pairing a number satisfies
 * a login sitting open in another tab.
 *
 * **Two modes.** `issue()` is the one above: the password has named the account
 * and the handset must then match it — the hardened mode. `open()` is signing in
 * from the handset alone: a code that names no account, answered by whichever
 * verified handset sends it. That drops the step that made the first one safe,
 * which turns it into a device-code flow with the weaknesses those have (a
 * relayed code, a recycled number); `SendAccessNotice` and `ENCERRAR` are what
 * answer them, and an account in the hardened mode is never signed in this way.
 * See README, "Signing in from the handset".
 *
 * The unbound challenge lives in the cache rather than on a row: there is no
 * row to put it on until somebody answers it.
 */
class ChallengeWhatsappLogin
{
    public const KEYWORD = 'LOGIN';

    public const CODE_LENGTH = 6;

    /**
     * Short, because the person is standing at the screen with the phone
     * already in their hand. Long enough to survive finding the right chat.
     */
    public const CODE_TTL_MINUTES = 10;

    /**
     * Answers one handset may send per ten minutes before it is ignored.
     *
     * The limit sits on the handset doing the guessing, not on the browser: a
     * guessed live unbound code signs the *victim's* browser into the
     * *guesser's* account (login CSRF), so the guesser is the one to slow down.
     * Silent past it, like any wrong code.
     */
    public const ANSWERS_PER_HANDSET = 10;

    /** The same unambiguous alphabet pairing uses: no O/0/I/1/S/5. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRTUVWXYZ2346789';

    public function __construct(private readonly MagicLoginLink $links) {}

    /**
     * Opens a challenge for somebody whose password has already checked out.
     *
     * Reissuing overwrites, so only the code currently on screen works — what
     * somebody who reloads the page expects, and what stops a stack of live
     * codes accumulating from abandoned attempts.
     */
    public function issue(User $user): string
    {
        $code = $this->generateCode();

        $user->forceFill([
            'whatsapp_login_code' => $code,
            'whatsapp_login_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
            'whatsapp_login_confirmed_at' => null,
        ])->save();

        return $code;
    }

    /**
     * Opens a challenge that names no account — signing in from the handset.
     *
     * The browser holds the code and nothing else, so there is no number field
     * and nothing to enumerate: whoever answers it from a verified handset is
     * who it signs in. `Cache::add` claims the code, so two open challenges
     * never share one.
     */
    public function open(): string
    {
        do {
            $code = $this->generateCode();
        } while (! Cache::add(self::openKey($code), true, now()->addMinutes(self::CODE_TTL_MINUTES)));

        // `generateCode()` already skipped live bound codes; `add()` is what
        // settles a race between two browsers opening at once.

        return $code;
    }

    /**
     * Whether an unbound challenge is still waiting to be used.
     */
    public function isOpen(string $code): bool
    {
        return Cache::has(self::openKey($code));
    }

    /**
     * Who answered an unbound challenge, if anybody has.
     */
    public function answeredBy(string $code): ?int
    {
        return $this->isOpen($code) ? Cache::get(self::answerKey($code)) : null;
    }

    /**
     * Spends an unbound challenge — on sign-in, and on refusing one.
     */
    public function close(string $code): void
    {
        Cache::forget(self::openKey($code));
        Cache::forget(self::answerKey($code));
    }

    /**
     * Reads a login code out of an inbound message, or null when it is not one.
     *
     * Tried **before** the assistant classifier, like pairing: without that,
     * "LOGIN ABC123" from a paired salesperson would be sent to a language
     * model to be interpreted — a paid call, a wrong answer, and a second
     * factor that silently does not work.
     */
    public static function codeFrom(string $message): ?string
    {
        $matched = preg_match(
            '/^\s*'.self::KEYWORD.'\s+([A-Z0-9]{'.self::CODE_LENGTH.'})\s*$/i',
            $message,
            $matches,
        );

        return $matched ? Str::upper($matches[1]) : null;
    }

    /**
     * Marks a challenge answered, if the code is live **and** came from the
     * right handset.
     *
     * The second half is what makes this a factor rather than a formality.
     * Without it, anybody who could read the code off a screen could complete
     * the login from their own phone — which is the exact attack a second
     * factor is meant to survive.
     *
     * A code no account holds is tried as an unbound challenge instead
     * (`answer()`), where the sender is who it signs in. Bound first, because a
     * bound code proves more and must never be read as the weaker kind.
     *
     * Runs with no tenant: the webhook has not resolved one and cannot, since
     * the organization is a property of the user this is about to find. Only
     * possible because `users` sits outside RLS. Singular
     * `withoutGlobalScope`, so a removed member stays soft-deleted and out of
     * reach.
     */
    public function confirm(string $code, string $from): ?User
    {
        $whatsappNumber = PhoneNumber::normalize($from);

        if (blank($whatsappNumber) || ! $this->withinAnswerLimit($whatsappNumber)) {
            return null;
        }

        $code = Str::upper($code);

        $user = User::withoutGlobalScope('organization')
            ->where('whatsapp_login_code', $code)
            ->where('whatsapp_login_expires_at', '>', now())
            ->first();

        if (! $user) {
            return $this->answer($code, $whatsappNumber);
        }

        // The handset has to be the one already paired to this account.
        if (! PhoneNumber::matches($user->whatsapp_number, $whatsappNumber)) {
            return null;
        }

        $user->forceFill(['whatsapp_login_confirmed_at' => now()])->save();

        return $user;
    }

    /**
     * Records who answered an unbound challenge.
     *
     * The **sender** is the account: resolved by the handset, verified handsets
     * only, the way every other inbound message is. An unknown number gets the
     * silence any unknown number gets. First answer wins — `Cache::add` — so an
     * answered challenge cannot be rebound to somebody else by a second one.
     *
     * Recorded for an account in the hardened mode too. It is not signed in (the
     * poll refuses it), but the page has to learn to ask for the password.
     *
     * **An answer that will sign somebody in is replied to at once**, with a
     * sign-in link (`reply()`). Hanging the reply off `Cache::add` is what makes
     * it once-only: a redelivered `LOGIN` loses the `add()` and sends nothing.
     */
    private function answer(string $code, string $whatsappNumber): ?User
    {
        if (! $this->isOpen($code)) {
            return null;
        }

        $sender = User::forWhatsappNumber($whatsappNumber);

        if (! $sender) {
            return null;
        }

        if (! Cache::add(self::answerKey($code), $sender->getKey(), now()->addMinutes(self::CODE_TTL_MINUTES))) {
            return null;
        }

        $this->reply($sender);

        return $sender;
    }

    /**
     * Answers the person in WhatsApp, where sending the code left them.
     *
     * On a phone the tab that opened the challenge is in the background, maybe
     * in a browser that is not the phone's default (Instagram's, an e-mail
     * app's) and that nothing links back to. The reply carries a
     * `MagicLoginLink`, which signs in whichever browser it opens in, so the
     * person is never limited by where they started. Two doors, each good once:
     * the tab still completes on its own poll and the link is independent of it
     * — neither spends the other, because a backgrounded tab can complete while
     * the person is still in WhatsApp, and a link that died then would put them
     * back where they started.
     *
     * It is also the sign-in's announcement, with `ENCERRAR`, which is why the
     * tab's completion sends none: one message per sign-in, sent when the code
     * is answered — earlier than the tab polls, so a relayed code is heard about
     * sooner.
     *
     * Not for the hardened mode, whose sign-in this is not: no session is
     * granted here, and a link would walk past the password.
     */
    private function reply(User $sender): void
    {
        if ($sender->wantsWhatsappTwoFactor()) {
            return;
        }

        SendAccessNotice::dispatch(
            $sender->organization_id,
            $sender->getKey(),
            SendAccessNotice::codeConfirmed($this->links->issue($sender)),
        );
    }

    private function withinAnswerLimit(string $whatsappNumber): bool
    {
        return RateLimiter::attempt(
            'whatsapp-login-answers:'.$whatsappNumber,
            self::ANSWERS_PER_HANDSET,
            fn () => true,
            decaySeconds: 600,
        ) !== false;
    }

    /**
     * Whether a challenge has been answered, for the browser that is waiting.
     *
     * The code is the handle: the poll has to prove it is asking about *its*
     * challenge and not simply about this account, or a stale tab would let
     * itself in on somebody else's confirmation.
     */
    public function isConfirmed(User $user, string $code): bool
    {
        return $user->whatsapp_login_code === Str::upper($code)
            && $user->whatsapp_login_confirmed_at !== null
            && $user->whatsapp_login_expires_at?->isFuture();
    }

    /**
     * Spends the challenge. Called the moment the session is granted, so one
     * confirmation cannot be replayed into a second sign-in.
     */
    public function forget(User $user): void
    {
        $user->forceFill([
            'whatsapp_login_code' => null,
            'whatsapp_login_expires_at' => null,
            'whatsapp_login_confirmed_at' => null,
        ])->save();
    }

    /**
     * Where the person taps to answer, with the message already written.
     *
     * Null when the assistant number is unconfigured — the screen says so
     * rather than rendering a link to nowhere.
     */
    public static function replyUrl(string $code): ?string
    {
        $number = config('services.whatsapp.assistant.number');

        return blank($number)
            ? null
            : 'https://wa.me/'.$number.'?text='.rawurlencode(self::KEYWORD.' '.$code);
    }

    private function generateCode(): string
    {
        $last = strlen(self::ALPHABET) - 1;

        do {
            $code = collect(range(1, self::CODE_LENGTH))
                ->map(fn () => self::ALPHABET[random_int(0, $last)])
                ->implode('');
        } while ($this->codeIsTaken($code));

        return $code;
    }

    /**
     * Two people holding one live code would let either answer the other's
     * challenge — and the handset check would not catch it, because each is at
     * their own. An open unbound challenge counts: `confirm()` reads a code as
     * bound first, so sharing one would quietly take the unbound one out.
     */
    private function codeIsTaken(string $code): bool
    {
        return $this->isOpen($code) || User::withoutGlobalScope('organization')
            ->where('whatsapp_login_code', $code)
            ->where('whatsapp_login_expires_at', '>', now())
            ->exists();
    }

    private static function openKey(string $code): string
    {
        return 'whatsapp-login:open:'.Str::upper($code);
    }

    private static function answerKey(string $code): string
    {
        return 'whatsapp-login:answer:'.Str::upper($code);
    }
}
