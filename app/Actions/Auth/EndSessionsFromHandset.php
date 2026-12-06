<?php

namespace App\Actions\Auth;

use App\Jobs\SendAccessNotice;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `ENCERRAR`, sent from the account's own handset: every session of the
 * account ends.
 *
 * The lever the sign-in notice offers ("Não foi você? Responda ENCERRAR"), and
 * the only one an account without a password has away from a browser. It works
 * whenever the handset sends it, not only after a notice — a relayed session
 * may be noticed late.
 *
 * **Not `SAIR`.** `Shortcuts` lists `sair` under `AssistantIntent::Stop`, so to
 * every salesperson today it means "stop the notices"; reusing it would sign out
 * people who meant to mute. Anchored to the whole message and recognised before
 * the classifier, like `PAREAR` and `LOGIN`, so a sentence that happens to
 * contain the word is a sentence.
 */
class EndSessionsFromHandset
{
    public const KEYWORD = 'ENCERRAR';

    /**
     * Confirmations per account per hour. The sessions end on every message;
     * what is capped is the billed reply, so a handset repeating the word
     * cannot make AKOP Pro emit messages on demand.
     */
    private const REPLIES_PER_HOUR = 3;

    public function __construct(
        private readonly RevokeSessions $revokeSessions,
    ) {}

    public static function matches(string $message): bool
    {
        return preg_match('/^\s*'.self::KEYWORD.'\s*$/iu', $message) === 1;
    }

    /**
     * Runs with no tenant — `users` is outside RLS and the handset lookup is the
     * only read, the same reason `ChallengeWhatsappLogin::confirm()` gives.
     */
    public function handle(string $from): void
    {
        $user = User::forWhatsappNumber($from);

        // An unknown number gets the silence any unknown number gets.
        if (! $user) {
            return;
        }

        $this->revokeSessions->handle($user);

        $allowed = RateLimiter::attempt(
            'end-sessions-reply:'.$user->getKey(),
            self::REPLIES_PER_HOUR,
            fn () => true,
            decaySeconds: 3600,
        );

        if ($allowed !== false) {
            SendAccessNotice::dispatch($user->organization_id, $user->getKey(), SendAccessNotice::SESSIONS_ENDED);
        }
    }
}
