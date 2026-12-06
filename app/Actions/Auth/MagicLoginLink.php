<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * One tap from WhatsApp into the site. Two messages carry it: the welcome the
 * sign-up conversation ends with, and the reply to a `LOGIN` code
 * (`ChallengeWhatsappLogin::answer()`), which is what brings a person who
 * started in a browser they cannot find again back into one that works.
 *
 * It is a bearer credential sent into a thread that can be forwarded, which is
 * why this was refused once (see the README, "The sign-up ends with a sign-in
 * link"). What makes it acceptable is how little it can do:
 *
 * - **Short and single-use.** Fifteen minutes, and redeeming it deletes it
 *   (`Cache::pull`), so a forward found later opens nothing.
 * - **Opening it signs nobody in.** The GET is a page with an "Entrar" button;
 *   only the POST redeems. A link preview, a scanner or a curious tap spends
 *   nothing.
 * - **Announced on the handset**, with `ENCERRAR`, exactly as a handset
 *   sign-in is (`SendAccessNotice`).
 * - **Never for the hardened mode** — password and handset — which a link from
 *   the chat would otherwise walk straight past.
 * - **Dead after `ENCERRAR`.** The token remembers when it was issued, and one
 *   from before the account's sessions were revoked opens nothing. Without
 *   that, a forwarded link outlives the word that was meant to end it.
 *
 * The token is kept hashed, so the cache holds nothing that opens anything.
 */
class MagicLoginLink
{
    public const TTL_MINUTES = 15;

    public function issue(User $user): string
    {
        $token = Str::random(48);

        Cache::put(self::key($token), [
            'user_id' => $user->getKey(),
            'issued_at' => now()->format('Y-m-d H:i:s.u'),
        ], now()->addMinutes(self::TTL_MINUTES));

        return route('login.link.show', ['token' => $token]);
    }

    /**
     * Whom a live token names, without spending it.
     */
    public function peek(string $token): ?User
    {
        return $this->user(Cache::get(self::key($token)));
    }

    /**
     * Spends the token — first caller wins — and returns whom it named.
     */
    public function redeem(string $token): ?User
    {
        return $this->user(Cache::pull(self::key($token)));
    }

    private function user(mixed $entry): ?User
    {
        if (! is_array($entry) || ! isset($entry['user_id'], $entry['issued_at'])) {
            return null;
        }

        // Read fresh: the member may have been removed, or the handset
        // unpaired, since the link was sent. `users` is outside RLS and there
        // is no tenant here, so the scope is dropped by name.
        $user = User::withoutGlobalScope('organization')->find($entry['user_id']);

        if (! $user?->hasVerifiedWhatsapp()) {
            return null;
        }

        // Microseconds on both sides, for the reason `sessionsRevokedAt()`
        // keeps them: a link issued in the same second as `ENCERRAR` but before
        // it must not compare equal and survive.
        $revokedAt = $user->sessions_revoked_at;

        return $revokedAt && Date::parse($entry['issued_at'])->lessThanOrEqualTo($revokedAt) ? null : $user;
    }

    private static function key(string $token): string
    {
        return 'magic-login:'.hash('sha256', $token);
    }
}
