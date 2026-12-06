<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * States the referrer policy instead of inheriting whatever the browser defaults
 * to.
 *
 * It matters because some of this app's URLs are secrets. A team invitation is a
 * signed link — the signature lives in the query string — and `resources/css/app.css`
 * imports fonts from `fonts.googleapis.com`, so rendering that page fires a
 * cross-origin request that carries a `Referer`. Under a permissive policy the
 * full URL, signature and all, would travel to a third party.
 *
 * Every current browser already defaults to `strict-origin-when-cross-origin`,
 * which sends only the origin across origins and would not leak it. Sending the
 * header makes that a property of the application rather than of whichever
 * browser the person happens to use.
 *
 * The value chosen matches that default deliberately: same-origin navigation
 * keeps the full referrer (so in-app links behave normally), cross-origin gets
 * the bare origin, and an HTTPS→HTTP downgrade gets nothing. `same-origin` would
 * be stricter still, at the cost of outbound links from the landing page losing
 * all attribution — a product call, not a security one.
 */
class SetReferrerPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }
}
