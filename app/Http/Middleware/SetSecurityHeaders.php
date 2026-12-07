<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a browser is told it may do with a page of this app.
 *
 * **`Content-Security-Policy`** is the second lock behind Blade's escaping. The
 * app shows text strangers wrote (a WhatsApp message, a contact's name), and
 * without a policy one unescaped echo is script running in a salesperson's
 * session. With it, an inline `<script>` or an `onclick=` does not run at all:
 * JavaScript comes from the Vite build or not at all, which is why no view
 * carries any (`SecurityHeadersTest` refuses one). Inline *styles* stay allowed:
 * views set a colour or a delay with `style=`, and the framework's own error
 * pages carry a `<style>`.
 *
 * Two outside origins are in it, and each has one reason: Google Fonts, which
 * `resources/css/app.css` imports, and Meta, whose SDK opens the window that
 * renews a Coexistence line (`whatsapp-signup.js`). A new one is added here,
 * and fails silently until it is — the browser's console is the only place that
 * says so.
 *
 * **`frame-ancestors 'none'`**, with `X-Frame-Options` for what does not read
 * it: nobody embeds this app, and a page that can be framed can be clicked
 * through by whoever framed it.
 *
 * **`Referrer-Policy`**, because some of this app's URLs are secrets: a signed
 * password link carries its signature in the query string, and the page that
 * renders it fetches fonts from a third party. `strict-origin-when-cross-origin`
 * is what browsers default to; sending it makes that a property of the
 * application. `same-origin` would be stricter, at the cost of outbound links
 * losing all attribution — a product call, not a security one.
 */
class SetSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        return static::stamp($next($request));
    }

    /**
     * Also called by the `Exceptions::respond()` hook in `bootstrap/app.php`,
     * for the responses that never pass through this middleware.
     */
    public static function stamp(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', static::isDebugPage($response)
            ? "frame-ancestors 'none'"
            : static::policy());

        return $response;
    }

    private static function policy(): string
    {
        $dev = static::viteDevServer();

        $directives = [
            'default-src' => ["'self'", ...$dev],
            'script-src' => ["'self'", 'https://connect.facebook.net', ...$dev],
            'style-src' => ["'self'", "'unsafe-inline'", 'https://fonts.googleapis.com', ...$dev],
            'font-src' => ["'self'", 'https://fonts.gstatic.com', ...$dev],
            // `data:` is the preview of a photo picked but not saved (avatar.js).
            'img-src' => ["'self'", 'data:', 'https://*.facebook.com', ...$dev],
            'connect-src' => ["'self'", 'https://*.facebook.com', 'https://connect.facebook.net', ...$dev],
            'frame-src' => ['https://*.facebook.com'],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'none'"],
        ];

        return collect($directives)
            ->map(fn (array $sources, string $name) => $name.' '.implode(' ', $sources))
            ->implode('; ');
    }

    /**
     * `npm run dev` serves the assets from an origin of its own, over a
     * websocket too. Empty wherever the build is what is served.
     *
     * @return array<int, string>
     */
    private static function viteDevServer(): array
    {
        if (! Vite::isRunningHot()) {
            return [];
        }

        $origin = rtrim(trim((string) file_get_contents(Vite::hotFile())), '/');

        return [$origin, preg_replace('/^http/', 'ws', $origin)];
    }

    /**
     * The framework's exception page, drawn only with debug on, is built out of
     * inline script.
     */
    private static function isDebugPage(Response $response): bool
    {
        return config('app.debug') && $response->isServerError() && isset($response->exception);
    }
}
