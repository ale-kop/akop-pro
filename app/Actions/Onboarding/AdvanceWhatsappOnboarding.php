<?php

namespace App\Actions\Onboarding;

use App\Enums\OnboardingStep;
use App\Jobs\SendOnboardingReply;
use App\Models\OrganizationInvite;
use App\Models\WhatsappOnboarding;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Signing up by messaging AKOP Pro's WhatsApp — the script, and the rule it
 * bends.
 *
 * `RecordAssistantEvent` answers an unrecognized number with nothing at all,
 * because an auto-responder is a spam amplifier with our name and our quality
 * rating on it. Sign-up cannot be silent, so this narrows the opening instead
 * of removing it: **`ENTRAR` is the second thing an unrecognized number may
 * send**, alongside `PAREAR`, and everything else still gets silence bar one
 * throttled hint.
 *
 * That is not the compromise it looks like. The keyword arrives prefilled from
 * a `wa.me?text=` link, so from the person's side it is still "tap the button
 * and hit send" — they never type a keyword. What it buys is that a stranger
 * who merely learns the number cannot make AKOP Pro emit messages: they would
 * have to know the keyword, and even then they get one conversation, capped at
 * three unusable answers.
 *
 * **Deliberately deterministic — no classifier anywhere in here.** The
 * assistant pays a model to read free text because a salesperson's question has
 * unbounded shape; "what is your name" does not. A model on this path would add
 * a paid call and seconds of latency per step, and would be the one component
 * between a stranger and an account that nobody can predict the behaviour of.
 *
 * It runs inside `ProcessWhatsAppWebhook`, which Meta retries, so every step is
 * written to be replay-safe: `last_wa_message_id` short-circuits a redelivery
 * before any of it runs a second time.
 */
class AdvanceWhatsappOnboarding
{
    public const KEYWORD = 'ENTRAR';

    public function __construct(
        private readonly CompleteWhatsappOnboarding $complete,
    ) {}

    /**
     * Where somebody taps to start a new organization, with `ENTRAR` already
     * written — the bare keyword, which founds one. A team's own link carries
     * its code instead (`OrganizationInvite::whatsappUrl()`).
     *
     * Null when the assistant number is unconfigured.
     */
    public static function signupUrl(): ?string
    {
        $number = config('services.whatsapp.assistant.number');

        return blank($number) ? null : 'https://wa.me/'.$number.'?text='.rawurlencode(self::KEYWORD);
    }

    /**
     * Whether a message is somebody asking to start.
     *
     * Anchored, like `PairSellerNumber::codeFrom()`: the keyword has to be the
     * whole message, optionally followed by a join code. A message that merely
     * contains the word — "vou entrar em contato" — is not a sign-up request,
     * and treating it as one would answer strangers who wrote to us by mistake.
     */
    public static function matches(string $message): bool
    {
        return (bool) preg_match(self::pattern(), $message);
    }

    /**
     * The organization join code carried by a start message, if any.
     *
     * Bare `ENTRAR` starts a company of its own; `ENTRAR <code>` joins one that
     * already exists. One keyword rather than two because the person does not
     * type either — the difference is which link they tapped.
     */
    public static function inviteCodeFrom(string $message): ?string
    {
        preg_match(self::pattern(), $message, $matches);

        return filled($matches[1] ?? null) ? Str::upper($matches[1]) : null;
    }

    public function handle(string $from, string $text, ?string $messageId = null): void
    {
        $whatsappNumber = PhoneNumber::normalize($from);

        if (blank($whatsappNumber)) {
            return;
        }

        $onboarding = WhatsappOnboarding::forNumber($whatsappNumber);

        // Meta redelivers what it does not get a 200 for, and the controller
        // answered 200 long before this ran. Without this, a redelivery asks
        // the same question twice — or, at the last step, runs completion
        // again.
        if ($messageId && $onboarding?->last_wa_message_id === $messageId) {
            return;
        }

        // Starting wins over an in-progress conversation. Somebody who taps the
        // link again means "start over", and reading `ENTRAR` as an answer to
        // "qual o seu nome?" would name them after the keyword.
        if (self::matches($text)) {
            $this->start($whatsappNumber, $text, $onboarding, $messageId);

            return;
        }

        if ($onboarding && ! $onboarding->isComplete() && ! $onboarding->isStale()) {
            // Silence rather than the hint below: the ceiling exists to stop
            // one outbound message per inbound one, and a hint here would
            // reinstate exactly that at a slower rate.
            if ($onboarding->isExhausted()) {
                return;
            }

            $this->answer($onboarding, $text, $messageId);

            return;
        }

        $this->hint($whatsappNumber);
    }

    /**
     * Opens (or restarts) a conversation.
     *
     * A join code is resolved here rather than at completion, because getting
     * it wrong is worth saying immediately: somebody who tapped a colleague's
     * revoked link should hear so before typing their name and e-mail, not
     * after.
     */
    private function start(
        string $whatsappNumber,
        string $text,
        ?WhatsappOnboarding $onboarding,
        ?string $messageId,
    ): void {
        $invite = $this->resolveInvite(self::inviteCodeFrom($text));

        // A code was offered and did not resolve to a usable link. Nothing is
        // started: the person's intent was to join a specific team, and
        // silently opening a company of their own instead would be a
        // surprising thing to discover later.
        if ($invite === false) {
            $onboarding = $this->record($whatsappNumber, $onboarding, [
                'step' => OnboardingStep::AwaitingName->value,
                'last_wa_message_id' => $messageId,
            ]);

            $this->say($onboarding, implode("\n\n", [
                'Esse convite não está mais válido — links de equipe podem ser trocados pelo administrador.',
                'Peça o link novo para quem te chamou. Se preferir criar a conta da sua própria empresa, é só mandar *ENTRAR*.',
            ]));

            return;
        }

        $onboarding = $this->record($whatsappNumber, $onboarding, [
            'step' => OnboardingStep::AwaitingName->value,
            'name' => null,
            'organization_invite_id' => $invite?->id,
            // Known already for a join, and only at completion for a new
            // organization. Stamped here because `organization_invites` is
            // under RLS: without the id on the row, completion has no way to
            // enter the tenant and would read a live invitation as a revoked
            // one.
            'organization_id' => $invite?->organization_id,
            'user_id' => null,
            'completed_at' => null,
            'invalid_answers' => 0,
            'last_wa_message_id' => $messageId,
        ]);

        // A bare ENTRAR says what it is doing, because the commonest mistake
        // is somebody who was invited founding an organization of their own
        // from the landing page instead of the link. It rides in a message
        // that is sent anyway, so the warning costs nothing.
        $this->say($onboarding, $invite
            ? 'Boas-vindas ao AKOP Pro! Você foi convidado para a equipe da *'.$invite->organization?->name.'*.'."\n\n".'Só preciso do seu nome: como você se chama?'
            : 'Boas-vindas ao AKOP Pro! Isto cria uma organização nova. Se você foi convidado para a equipe de alguém, use o link do convite no lugar.'."\n\n".'Para criar a conta da sua empresa, só preciso do seu nome: como você se chama?');
    }

    /**
     * One answer, at whichever step the conversation is on.
     */
    private function answer(WhatsappOnboarding $onboarding, string $text, ?string $messageId): void
    {
        $onboarding->forceFill(['last_wa_message_id' => $messageId])->save();

        match ($onboarding->step) {
            OnboardingStep::AwaitingName => $this->answerName($onboarding, $text),
            // A completed or unrecognized step reaching here means the row was
            // written by a deploy this code does not match. Silence beats
            // guessing.
            default => null,
        };
    }

    private function answerName(WhatsappOnboarding $onboarding, string $text): void
    {
        $name = trim(preg_replace('/\s+/', ' ', $text));

        // Two characters and a letter somewhere. Not a real name check — there
        // is no such thing — only enough to catch a stray "ok" or an emoji, so
        // the account is not created under one.
        if (Str::length($name) < 2 || Str::length($name) > 255 || ! preg_match('/\p{L}/u', $name)) {
            $this->reprompt($onboarding, 'Não consegui ler seu nome. Pode escrever só o nome e o sobrenome?');

            return;
        }

        $onboarding->forceFill([
            'name' => $name,
            'invalid_answers' => 0,
        ])->save();

        // The only question. The handset is proved by the conversation and the
        // name is all an account needs; the rest is offered afterwards.
        $this->say($onboarding, $this->complete->handle($onboarding));
    }

    /**
     * An answer that could not be used, and the ceiling that stops it repeating
     * forever.
     */
    private function reprompt(WhatsappOnboarding $onboarding, string $text): void
    {
        $onboarding->forceFill(['invalid_answers' => $onboarding->invalid_answers + 1])->save();

        if ($onboarding->isExhausted()) {
            $this->say($onboarding, 'Vou parar por aqui para não encher o seu WhatsApp. Quando quiser retomar, é só mandar *ENTRAR*.');

            return;
        }

        $this->say($onboarding, $text);
    }

    /**
     * The one message somebody who never identified themselves can cause.
     *
     * Two independent ceilings, because they fail differently. Per number, once
     * a day, so a single handset is useless as an amplifier however often it
     * writes. Globally, a daily cap — not a capacity limit but a tripwire: the
     * number of strangers who independently text a Brazilian sales tool in a
     * day is small, and a day that clears the cap is a day somebody is doing
     * this on purpose. Past either, silence, exactly as before this feature
     * existed.
     */
    private function hint(string $whatsappNumber): void
    {
        if (! config('akop.onboarding.cold_reply')) {
            return;
        }

        $allowed = RateLimiter::attempt(
            'onboarding-hint:'.$whatsappNumber,
            1,
            fn () => true,
            decaySeconds: 86_400,
        );

        if ($allowed === false) {
            return;
        }

        $capped = RateLimiter::attempt(
            'onboarding-hint-global:'.now()->toDateString(),
            (int) config('akop.onboarding.cold_reply_daily_cap'),
            fn () => true,
            decaySeconds: 86_400,
        );

        if ($capped === false) {
            return;
        }

        SendOnboardingReply::dispatch(
            null,
            $whatsappNumber,
            'Oi! Aqui é o AKOP Pro. Para criar a conta da sua empresa, mande *ENTRAR*. Se você foi convidado para a equipe de alguém, abra o link que a pessoa te enviou.',
        );
    }

    /**
     * Resolves a join code to its invite.
     *
     * Three answers, and they are genuinely three: `null` — no code was
     * offered, so this is a new organization; an `OrganizationInvite` — a live
     * link; and `false` — a code that was offered and is not usable, which is
     * the one the caller has to say something about.
     *
     * The organization is entered to read the invite and left again on the way
     * out (`OrganizationInvite::forCode()`). `organization_invites` is under RLS,
     * so the row is unreadable without it — but `whatsapp_onboardings`
     * deliberately is not, and the caller writes there next. A tenant left set
     * here would be inherited by the next message in the same webhook payload,
     * which may well be another company's conversation.
     */
    private function resolveInvite(?string $code): OrganizationInvite|false|null
    {
        if (blank($code)) {
            return null;
        }

        return OrganizationInvite::forCode($code) ?? false;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(string $whatsappNumber, ?WhatsappOnboarding $onboarding, array $attributes): WhatsappOnboarding
    {
        $attributes['last_message_at'] = now();

        if ($onboarding) {
            $onboarding->forceFill($attributes)->save();

            return $onboarding;
        }

        return WhatsappOnboarding::create([
            'whatsapp_number' => $whatsappNumber,
            ...$attributes,
        ]);
    }

    private function say(WhatsappOnboarding $onboarding, string $text): void
    {
        $onboarding->forceFill(['last_message_at' => now()])->save();

        SendOnboardingReply::dispatch($onboarding->id, $onboarding->whatsapp_number, $text);
    }

    private static function pattern(): string
    {
        return '/^\s*'.self::KEYWORD.'(?:\s+([A-Z0-9]{'.OrganizationInvite::CODE_LENGTH.'}))?\s*$/iu';
    }
}
