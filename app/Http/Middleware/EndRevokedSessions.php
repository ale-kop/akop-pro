<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Http\Request;

/**
 * Drops a session signed in before its account's last revocation.
 *
 * The other half of `RevokeSessions`, and the sibling of
 * `AuthenticateWebSession`: that one ends sessions by comparing a password hash,
 * which an account with no password does not have, and this one by comparing
 * when the session was signed in (`StampSessionSignIn`) against
 * `users.sessions_revoked_at`.
 *
 * **A session with no stamp counts as old once the column is set.** Every
 * session from before this shipped has none, and so does one somebody signed
 * in some way the listener did not see; letting those through would leave
 * exactly the sessions nobody accounted for alive across their own revocation.
 * While the column is null nothing is compared, so the deploy signs nobody out.
 *
 * Skips itself off the `web` guard, for the reason `AuthenticateWebSession`
 * gives: a sign-in stamp only exists on a session. Marked `AuthenticatesSessions`
 * so the framework's priority list runs it where it runs that one — after `auth`
 * has picked the guard, before any binding reads a tenant table.
 */
class EndRevokedSessions implements AuthenticatesSessions
{
    /**
     * When this session was signed in, in microseconds since the epoch — a
     * timezone-free number, compared against a naive column read back in
     * `app.timezone`.
     */
    public const STAMP = 'signed_in_at';

    public function __construct(
        private readonly AuthFactory $auth,
    ) {}

    public function handle(Request $request, Closure $next)
    {
        if ($this->auth->getDefaultDriver() !== 'web' || ! $request->hasSession()) {
            return $next($request);
        }

        $revokedAt = $request->user()?->sessions_revoked_at;

        if ($revokedAt === null) {
            return $next($request);
        }

        $signedInAt = $request->session()->get(self::STAMP);

        if (! is_int($signedInAt) || $signedInAt < (int) $revokedAt->getPreciseTimestamp()) {
            $this->auth->guard()->logoutCurrentDevice();
            $request->session()->flush();

            throw new AuthenticationException('Unauthenticated.', ['web'], route('login.create'));
        }

        return $next($request);
    }
}
