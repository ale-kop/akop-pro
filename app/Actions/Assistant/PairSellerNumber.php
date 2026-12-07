<?php

namespace App\Actions\Assistant;

use App\Actions\Auth\AnnounceHandsetChange;
use App\Actions\Auth\RevokeSessions;
use App\Actions\LinkedDevice\EndLinkedDevices;
use App\Exceptions\WhatsappNumberReassigned;
use App\Models\User;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Connects a salesperson's own WhatsApp to AKOP Pro, so notices have a
 * destination and commands have an identity.
 *
 * The pairing runs **inbound**: the app shows a code, the salesperson sends
 * "PAREAR <code>" to AKOP Pro's number, and the webhook lands here. Sending a
 * code the other way would mean messaging someone who has never written to us —
 * outside Meta's 24h window, so it would need an AUTHENTICATION template, its
 * own approval and its own cost. Inbound solves three things at once: no
 * template, possession is proved by the message existing, and the 24h window
 * opens for free.
 *
 * The fourth thing it solves is the one that would have been hardest to debug.
 * A Brazilian mobile does not have a single spelling — Meta's `wa_id` may or
 * may not carry the 9th digit (`5520988880001` vs `552088880001`) — so a number
 * typed into a form is not reliably the number a webhook arrives from. What
 * gets stored here is Meta's own `from`, never anything the person typed, which
 * removes the entire class of mismatch instead of trying to guess around it.
 */
class PairSellerNumber
{
    public const KEYWORD = 'PAREAR';

    public const CODE_LENGTH = 6;

    public const CODE_TTL_MINUTES = 15;

    /**
     * Codes one handset may send per ten minutes before it is ignored, as
     * `ChallengeWhatsappLogin::ANSWERS_PER_HANDSET` does for `LOGIN`: a guessed
     * live code binds the guesser's phone to somebody else's account.
     */
    public const ATTEMPTS_PER_HANDSET = 10;

    /**
     * No O/0/I/1/S/5: the code is read off a screen and typed into a phone, and
     * the pairing failing over a misread character is a support ticket about a
     * feature nobody has managed to turn on yet.
     */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRTUVWXYZ2346789';

    public function __construct(
        private readonly RevokeSessions $revokeSessions,
        private readonly EndLinkedDevices $endLinkedDevices,
        private readonly AnnounceHandsetChange $announce,
    ) {}

    /**
     * Issues (or reissues) the code the salesperson has to send in.
     *
     * Reissuing overwrites: only the latest code shown on screen is the one
     * that works, which is what someone who reopens the page expects.
     */
    public function issue(User $user): string
    {
        $code = $this->generateCode();

        $user->forceFill([
            'whatsapp_pairing_code' => $code,
            'whatsapp_pairing_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
        ])->save();

        return $code;
    }

    /**
     * Reads a pairing code out of an inbound message, or null when it is not a
     * pairing attempt.
     *
     * Called before the sender is known — a pairing message is by definition the
     * one thing an unrecognized number is allowed to send.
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
     * Whether an outstanding code is still good — the one on the person's screen.
     */
    public static function hasLiveCode(User $user): bool
    {
        return filled($user->whatsapp_pairing_code) && (bool) $user->whatsapp_pairing_expires_at?->isFuture();
    }

    public function withinAttemptLimit(string $from): bool
    {
        return RateLimiter::attempt(
            'whatsapp-pairing-attempts:'.PhoneNumber::normalize($from),
            self::ATTEMPTS_PER_HANDSET,
            fn () => true,
            decaySeconds: 600,
        ) !== false;
    }

    /**
     * Whose code this is, while it is live.
     *
     * No tenant: the webhook has not resolved one yet, and cannot — the
     * organization is a property of the user this lookup is about to find.
     * Possible only because `users` sits outside RLS (README, "Why `users` is
     * left out"). Singular `withoutGlobalScope`, so a removed member stays
     * soft-deleted and out of reach.
     */
    public function claimant(string $code): ?User
    {
        return User::withoutGlobalScope('organization')
            ->where('whatsapp_pairing_code', Str::upper($code))
            ->where('whatsapp_pairing_expires_at', '>', now())
            ->first();
    }

    /**
     * Binds the number the message came from to whoever holds the code.
     *
     * Takes the number from whoever had it, so the webhook asks first when that
     * is another live account (`TransferSellerNumber`).
     *
     * Returns null when the code is unknown or expired — the caller answers
     * nothing in that case, the same silence any unrecognized number gets.
     */
    public function claim(string $code, string $from): ?User
    {
        $whatsappNumber = PhoneNumber::normalize($from);

        if (blank($whatsappNumber)) {
            return null;
        }

        $user = $this->claimant($code);

        if (! $user) {
            return null;
        }

        // Read before `bind()` overwrites it.
        $previous = $user->hasVerifiedWhatsapp() ? $user->whatsapp_number : null;

        // `matches()` and not `!==`: the same line coming back in its other
        // Brazilian spelling is not a change of number.
        $replaced = $previous !== null && ! PhoneNumber::matches($previous, $whatsappNumber);

        // One transaction across both halves, as this was before `bind()` was
        // extracted. Split, a crash in between leaves the number bound with the
        // code still live — harmless in practice, since it would only re-bind
        // the same user, but atomicity here is free (`bind()` nests into this
        // one as a savepoint) and reasoning about it later is not.
        DB::transaction(function () use ($user, $whatsappNumber, $replaced) {
            $this->bind($user, $whatsappNumber);

            $user->forceFill([
                'whatsapp_pairing_code' => null,
                'whatsapp_pairing_expires_at' => null,
            ])->save();

            // A different handset replacing a verified one is how somebody
            // recovers from losing the old one, so what the old one granted ends
            // here — every session and token, this person's own browser
            // included, because the webhook has no browser to tell apart.
            if ($replaced) {
                $this->revokeSessions->handle($user);
                $this->releaseLines($user);
            }
        });

        // After the commit, so no notice goes out for a change that rolled back.
        if ($replaced) {
            $this->announce->handle($user, $previous);
        }

        return $user;
    }

    /**
     * Makes a number this user's, taking it off whoever held it.
     *
     * Extracted from `claim()` because WhatsApp sign-up needs exactly the same
     * thing by a different route: there the possession proof is the sign-up
     * conversation itself rather than a code, but the number still has to be
     * bound with the same care. Two copies of this would drift, and the drift
     * would present as a unique-violation 500 on one path only.
     *
     * The number is globally unique, so somebody else holding it has to be
     * released first. Possession is the stronger claim: whoever just sent the
     * message is demonstrably at the handset, while the old row is a
     * salesperson who changed companies, or a stale pairing nobody undid.
     * Releasing rather than refusing also keeps the unique index from turning a
     * legitimate re-pairing into a 500.
     *
     * The business line that is this handset comes along (`claimLine()`), for
     * the same reason and on the same proof.
     *
     * `withTrashed()` because the index does not care about `deleted_at`
     * either. `RemoveMember` now hands the number back when somebody leaves, so
     * this covers the rows removed before it did — without it, a corporate
     * handset passed to the next salesperson answers `PAREAR` with a unique
     * violation and no explanation.
     *
     * @param  User|null  $previousAccount  the same person's other account, which
     *                                      a change of organization takes the
     *                                      handset from on purpose — not a change
     *                                      of hands, so not reported as one
     */
    public function bind(User $user, string $whatsappNumber, ?User $previousAccount = null): void
    {
        $released = DB::transaction(function () use ($user, $whatsappNumber) {
            // Selected before the update rather than counted by it, because the
            // report below has to name *which* organizations lost the number and
            // an affected-rows count cannot. One indexed read on a path that
            // runs once per handset.
            $released = User::withoutGlobalScope('organization')
                ->withTrashed()
                ->whereIn('whatsapp_number', PhoneNumber::variants($whatsappNumber))
                ->whereKeyNot($user->getKey())
                ->get();

            // Each account losing the number loses the direct-connection device reading
            // it, in its own organization: the update below fires no model
            // events, across organizations, so nothing else would hear it.
            foreach ($released as $previous) {
                $this->endLinkedDevices->forUser($previous, 'handset_reassigned');
            }

            // And this account's own device, if it was reading another number.
            $this->endLinkedDevices->forUser($user, 'handset_changed', keepingNumber: $whatsappNumber);

            if ($released->isNotEmpty()) {
                User::withoutGlobalScope('organization')
                    ->withTrashed()
                    ->whereKey($released->modelKeys())
                    ->update([
                        'whatsapp_number' => null,
                        'whatsapp_verified_at' => null,
                        'whatsapp_notices' => false,
                    ]);
            }

            $user->forceFill([
                'whatsapp_number' => $whatsappNumber,
                'whatsapp_verified_at' => now(),
                // Pairing is the opt-in: nobody sends "PAREAR" to a number whose
                // entire purpose is notices without wanting them. "PARAR" turns
                // this back off without unpairing.
                'whatsapp_notices' => true,
            ])->save();

            $this->claimLine($user, $whatsappNumber);

            return $released;
        });

        $this->reportIfTakenFromAnotherOrganization(
            $user,
            $whatsappNumber,
            $previousAccount ? $released->reject(fn (User $row) => $row->is($previousAccount)) : $released,
        );
    }

    /**
     * Releasing inside one organization is routine; across organizations it is
     * one customer's assistant channel going dark for another's, with nobody
     * told. {@see WhatsappNumberReassigned} for why it proceeds anyway.
     *
     * Outside the transaction: a reporter that throws (a log that cannot be
     * written, say) must not roll back a pairing that has already succeeded.
     *
     * @param  Collection<int, User>  $released
     */
    private function reportIfTakenFromAnotherOrganization(User $user, string $whatsappNumber, Collection $released): void
    {
        $fromElsewhere = $released->filter(
            fn (User $previous) => $previous->organization_id !== $user->organization_id
        );

        if ($fromElsewhere->isEmpty()) {
            return;
        }

        rescue(fn () => report(WhatsappNumberReassigned::acrossOrganizations(
            $whatsappNumber,
            $fromElsewhere,
            $user,
        )), report: false);
    }

    /**
     * Drops the pairing entirely — the "desconectar" button on the profile.
     *
     * And ends the person's other sessions and extension token. Unpairing is
     * what somebody does about a handset they no longer hold, and whatever it
     * had signed in should not outlive the pairing. The browser that pressed the
     * button is kept: it is behind a session of the account's own.
     *
     * The owner is told by mail (`AnnounceHandsetChange`) here and not only on
     * a replacement: pairing another one after this finds no previous handset.
     */
    public function forget(User $user): void
    {
        $previous = $user->hasVerifiedWhatsapp() ? $user->whatsapp_number : null;

        $this->endLinkedDevices->forUser($user, 'handset_unpaired');

        $user->forceFill([
            'whatsapp_number' => null,
            'whatsapp_verified_at' => null,
            'whatsapp_notices' => false,
            'whatsapp_pairing_code' => null,
            'whatsapp_pairing_expires_at' => null,
        ])->save();

        $this->releaseLines($user);

        $this->revokeSessions->exceptThisBrowser($user);

        if ($previous !== null) {
            $this->announce->handle($user, $previous);
        }
    }

    /**
     * Lets go of the business lines this person owned that are no longer their
     * handset.
     *
     * The line connected is the person's login handset, and nothing else. Once
     * the login number changes — or goes, on unpairing — the old line no longer
     * corresponds to anybody, and leaving it assigned would keep filing its
     * customers' conversations under somebody who is no longer at that phone —
     * and, since `user_id` decides who reads a message's words, would keep them
     * reading a phone they put down. What `RemoveMember` already does for a
     * removal.
     *
     * The line that *is* the current handset stays: `bind()` has just claimed
     * it, and this runs after it.
     *
     * `whatsapp_numbers` is under RLS and the claim runs in the webhook with no
     * tenant, so the person's organization is entered for the write.
     */
    private function releaseLines(User $user): void
    {
        Tenancy::runFor($user->organization_id, function () use ($user) {
            $stale = WhatsappNumber::where('user_id', $user->getKey())
                ->get(['id', 'display_phone_number'])
                ->reject(fn (WhatsappNumber $line) => PhoneNumber::matches($line->display_phone_number, $user->whatsapp_number))
                ->modelKeys();

            if ($stale !== []) {
                WhatsappNumber::whereKey($stale)->update(['user_id' => null]);
            }
        });
    }

    /**
     * Makes the organization's business line that is this handset this
     * person's.
     *
     * Possession, again: whoever just proved they hold the phone holds its line,
     * taken from whoever had it — the colleague a company phone came from, or
     * nobody, since removing a member and unpairing both release lines. It is
     * the only way a line changes hands; there is no screen for it, because a
     * line's owner reads every message on it (`Interaction::textVisibleTo()`)
     * and an owner somebody else could choose is a way to read those messages
     * (README, "A message's words are its line owner's").
     *
     * The opposite direction from the binding the README forbids — a login
     * number written from a connection. Here the login number decides the line,
     * and nothing writes anybody's login.
     *
     * Inside the person's own organization only: `whatsapp_numbers` is under
     * RLS, and a line another organization connected is not theirs to claim.
     */
    private function claimLine(User $user, string $whatsappNumber): void
    {
        Tenancy::runFor($user->organization_id, function () use ($user, $whatsappNumber) {
            $lines = WhatsappNumber::query()
                ->get(['id', 'user_id', 'display_phone_number'])
                ->filter(fn (WhatsappNumber $line) => $line->user_id !== $user->getKey()
                    && PhoneNumber::matches($line->display_phone_number, $whatsappNumber))
                ->modelKeys();

            if ($lines !== []) {
                WhatsappNumber::whereKey($lines)->update(['user_id' => $user->getKey()]);
            }
        });
    }

    /**
     * A code that no other live pairing is using.
     *
     * The alphabet is small enough that a collision is not impossible, and two
     * salespeople sharing a code would pair the wrong account — the retry costs
     * one indexed query.
     */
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

    private function codeIsTaken(string $code): bool
    {
        return User::withoutGlobalScope('organization')
            ->where('whatsapp_pairing_code', $code)
            ->where('whatsapp_pairing_expires_at', '>', now())
            ->exists();
    }
}
