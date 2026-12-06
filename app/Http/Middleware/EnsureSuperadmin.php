<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The door to `/superadmin`, and it answers 404 rather than 403.
 *
 * A 403 confirms the area exists to anybody who types the path, which is
 * exactly what a support console should not do. For the same reason this
 * replaces `auth` on that group rather than sitting behind it: `auth` redirects
 * a guest to the login page, and a redirect is an answer too — "there is
 * something here, come back signed in". The null-safe call is what makes it
 * whole: no user is the same 404 as the wrong user.
 *
 * Resolving through the session guard works with or without `auth` in front, so
 * nothing is lost by being the only check.
 *
 * `can('superadmin')` and not `is_superadmin`: the gate is where the second
 * condition (the e-mail domain) lives, and a check written against the column
 * alone would quietly be the weaker one.
 */
class EnsureSuperadmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->can('superadmin'), 404);

        return $next($request);
    }
}
