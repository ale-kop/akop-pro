<?php

namespace App\Listeners;

use App\Http\Middleware\EndRevokedSessions;
use Illuminate\Auth\Events\Login;

/**
 * Writes into the session the moment it was signed in, which is what
 * `EndRevokedSessions` compares against the account's last revocation.
 *
 * A listener rather than a line in each controller, because not every sign-in
 * passes through one: a "lembrar de mim" cookie signs a browser back in from
 * inside `SessionGuard::user()`, on whatever request comes first. That path
 * fires `Login` like every `Auth::login()` does, and a session it opened with no
 * stamp would be dropped on its next request by the rule that an unstamped
 * session counts as old.
 */
class StampSessionSignIn
{
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        session()->put(EndRevokedSessions::STAMP, (int) now()->getPreciseTimestamp());
    }
}
