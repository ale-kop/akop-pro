<?php

namespace App\Support\Flare;

use Closure;
use Spatie\FlareClient\FlareMiddleware\FlareMiddleware;
use Spatie\FlareClient\ReportFactory;

/**
 * Takes the signature — and any credential carried in a path — out of the URL
 * before a report leaves for Flare.
 *
 * **`censor.body_fields` does not reach this.** Flare's Redactor is applied to
 * the request body, the headers and the parsed query bag — but
 * `SymfonyRequestAttributesProvider` also writes `url.full` (the raw
 * `$request->getUri()`), `url.path` and `url.query`, and none of them passes
 * through it. So a censored `signature` field and a fully intact
 * `?signature=…` in the same report is the default behaviour, not a
 * misconfiguration.
 *
 * That matters here more than it would elsewhere, because in this application a
 * signature *is* the credential. `invitation.store` is authorized by nothing
 * else: route model binding on it runs with no tenant, so unsigned it would
 * resolve any user by id. An exception on that route — a validation edge, a
 * database hiccup — would put a working invitation link into a third-party UI
 * that the whole team can read, and a signature cannot be revoked. The only way
 * to take one back is to remove the member.
 *
 * Runs last in the pipeline, which is what lets it rewrite what
 * `AddRequestInformation` has already put in: the `flare_middleware` collect is
 * the final entry in `FlareConfig::defaultCollects()`, and `CollectsResolver`
 * appends middleware in the order it walks them. `FlareReportingTest` pins that
 * ordering rather than trusting it — it is a fact about a package's internals,
 * and the failure mode if it ever changes is a silent leak of the one thing
 * this class exists to remove.
 */
class CensorSignedUrls implements FlareMiddleware
{
    /**
     * Laravel's own, from `UriSigner`/`URL::hasValidSignature()`. `expires` is
     * not itself secret, but it is half of what the signature covers and is
     * meaningless without it — dropping both keeps the report honest about
     * having withheld something, rather than showing a link that looks whole
     * and is not.
     */
    private const SIGNED_PARAMETERS = ['signature', 'expires'];

    /**
     * Credentials that live in a URL's *path*, where no parameter censor
     * reaches: a shared conversation link (`ConversationSharing`) is its token
     * and nothing else, live for a day, and an error on its page would put a
     * working link into Flare. Replaced segment by segment, keeping the route
     * readable for the same reason the parameters keep their key.
     */
    private const SECRET_PATH_SEGMENTS = [
        '#(/conversa/)[A-Za-z0-9]{48}#',
        // The sign-in link the WhatsApp sign-up ends with (MagicLoginLink):
        // the same shape, fifteen minutes instead of a day.
        '#(/login/link/)[A-Za-z0-9]{48}#',
    ];

    /**
     * The same credentials as route parameters: `LaravelRouteAttributesProvider`
     * reports them by name, beside the URL.
     */
    private const SECRET_ROUTE_PARAMETERS = ['token'];

    public function __construct(
        protected array $config = [],
    ) {}

    public function handle(ReportFactory $report, Closure $next): ReportFactory
    {
        foreach (['url.full', 'url.query', 'url.path'] as $attribute) {
            if (isset($report->attributes[$attribute])) {
                $report->attributes[$attribute] = $this->censor((string) $report->attributes[$attribute]);
            }
        }

        foreach (self::SECRET_ROUTE_PARAMETERS as $parameter) {
            if (isset($report->attributes['laravel.route.parameters'][$parameter])) {
                $report->attributes['laravel.route.parameters'][$parameter] = 'CENSORED';
            }
        }

        return $next($report);
    }

    /**
     * Replaces the value and keeps the key, rather than dropping the parameter.
     *
     * Whoever reads the report needs to know the request *was* signed — that is
     * often the whole explanation for how it reached a route with no session —
     * and a URL with the parameter silently missing tells them the opposite.
     */
    private function censor(string $url): string
    {
        foreach (self::SECRET_PATH_SEGMENTS as $segment) {
            $url = preg_replace($segment, '$1CENSORED', $url);
        }

        foreach (self::SIGNED_PARAMETERS as $parameter) {
            $url = preg_replace(
                '/(?<=[?&]|^)'.preg_quote($parameter, '/').'=[^&]*/',
                $parameter.'=CENSORED',
                $url,
            );
        }

        return $url;
    }
}
