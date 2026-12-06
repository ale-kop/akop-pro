<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ends every session a person holds.
 *
 * Laravel's own lever cannot do this for everyone. `AuthenticateSession`
 * compares a *password hash* and returns early when there is none, and
 * `logoutOtherDevices()` needs a password to rewrite — so an account without
 * one, which is every handset-only account phone-first sign-in will create,
 * would have no way to end the notebook left open or the session a relayed
 * code opened. The session store cannot be asked either: Redis keys sessions by
 * id, not by user. So the account carries the moment it revoked, and
 * `EndRevokedSessions` drops any session signed in before it.
 *
 * Two writes, one per way back in, and each is needed:
 *
 * - `sessions_revoked_at` ends the sessions that exist;
 * - rotating `remember_token` ends the "lembrar de mim" cookies, which would
 *   otherwise sign the dropped browsers straight back in — with a fresh stamp
 *   that survives the revocation.
 *
 * The triggers are the moments a person's access should be re-proved: a change
 * of password, a change of handset, unpairing, and "Sair dos outros
 * dispositivos" on the profile. See README, "Revoking sessions".
 */
class RevokeSessions
{
    public function handle(User $user): void
    {
        // One transaction: the two writes are one act, and half of it landing
        // would report success for a revocation that did not fully happen.
        DB::transaction(function () use ($user) {
            $user->forceFill([
                'sessions_revoked_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();
        });
    }

    /**
     * The same, asked for by a person in front of a browser that should stay.
     *
     * The browser stays by signing in again under the new state, which writes a
     * stamp later than the revocation — and, when it had one, a "lembrar de mim"
     * cookie carrying the token just rotated. Only from a web request: anywhere
     * else there is no browser to keep.
     */
    public function exceptThisBrowser(User $user): void
    {
        $this->handle($user);

        $guard = auth()->guard('web');

        $guard->login($user, request()->cookies->has($guard->getRecallerName()));
    }
}
