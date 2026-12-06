<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Session\Middleware\AuthenticateSession;

/**
 * Laravel's `AuthenticateSession`, restricted to the guard it was written for.
 *
 * It is what makes a password change log out the other browsers: it compares the
 * hash stored in the session against the user's current one and drops anything
 * stale. That only means something for the session guard, so it skips itself when
 * some other guard is the active one — the parent's `viaRemember()` has no meaning
 * off the session guard.
 *
 * Skipping by guard keeps the middleware in the `web` group, where no future
 * route group can forget it, instead of spreading `auth.session` across the
 * routes that authenticate by session.
 */
class AuthenticateWebSession extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        if ($this->auth->getDefaultDriver() !== 'web') {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
