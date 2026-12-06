<?php

namespace Tests\Feature;

use App\Support\Flare\CensorSignedUrls;
use Exception;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use ReflectionProperty;
use Spatie\FlareClient\Flare as FlareClient;
use Spatie\FlareClient\FlareMiddleware\AddRequestInformation;
use Tests\TestCase;

/**
 * What must never leave this application inside an error report.
 *
 * Every assertion here is about a *subtraction* from Flare's published
 * defaults, and subtractions are the kind of configuration that rots without
 * anything failing: the reports keep arriving, they simply start carrying more
 * than they should, and the only way anyone finds out is by reading one.
 *
 * The reasoning for each is in `config/flare.php`. This file is what makes the
 * reasoning enforceable.
 */
class FlareReportingTest extends TestCase
{
    /**
     * A signature is a credential in this application — `invitation.store` is
     * authorized by nothing else — and it cannot be revoked. Flare's own
     * `censor.body_fields` does not cover it: the Redactor is applied to the
     * body, the headers and the parsed query bag, while `url.full` is written
     * separately as the raw URI.
     */
    public function test_the_invitation_signature_never_reaches_a_report(): void
    {
        $url = URL::temporarySignedRoute('invitation.create', now()->addDay(), ['user' => 1]);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);

        $report = app(FlareClient::class)->createReport(new Exception('boom'));

        $report->addAttributes([
            'url.full' => $url,
            'url.query' => parse_url($url, PHP_URL_QUERY),
        ]);

        (new CensorSignedUrls)->handle($report, fn ($report) => $report);

        // The real signature Laravel just produced, not a stand-in for one.
        $this->assertNotEmpty($parameters['signature']);
        $this->assertStringNotContainsString($parameters['signature'], $report->attributes['url.full']);
        $this->assertStringNotContainsString($parameters['signature'], $report->attributes['url.query']);

        foreach (['url.full', 'url.query'] as $attribute) {
            $this->assertStringContainsString('signature=CENSORED', $report->attributes[$attribute]);
            $this->assertStringContainsString('expires=CENSORED', $report->attributes[$attribute]);
        }

        // The rest of the URL is the point of the report and must survive.
        $this->assertStringContainsString('/convite/', $report->attributes['url.full']);
    }

    /**
     * A shared conversation link is its token and nothing else, live for a
     * day — and it lives in the *path*, which no parameter censor reaches.
     * Flare reports the path three ways: in the full URL, on its own, and as
     * the route's named parameters.
     */
    public function test_a_shared_conversation_token_never_reaches_a_report(): void
    {
        $token = Str::random(48);
        $url = route('shared-conversation.show', ['token' => $token]);

        $report = app(FlareClient::class)->createReport(new Exception('boom'));

        $report->addAttributes([
            'url.full' => $url,
            'url.path' => (string) parse_url($url, PHP_URL_PATH),
            'laravel.route.parameters' => ['token' => $token],
        ]);

        (new CensorSignedUrls)->handle($report, fn ($report) => $report);

        $this->assertStringNotContainsString($token, json_encode($report->attributes));
        $this->assertStringContainsString('/conversa/CENSORED', $report->attributes['url.full']);
        $this->assertSame('/conversa/CENSORED', $report->attributes['url.path']);
    }

    /**
     * The censor can only rewrite what is already there, so it has to run after
     * `AddRequestInformation`. That ordering is a fact about a package's
     * internals — `flare_middleware` is the last entry in
     * `FlareConfig::defaultCollects()` and `CollectsResolver` appends in the
     * order it walks — and if a future version reorders it, the censor silently
     * stops censoring while every other test here still passes.
     */
    public function test_the_censor_runs_after_the_request_information_is_added(): void
    {
        $middleware = new ReflectionProperty(app(FlareClient::class)->reporter, 'middleware');

        $classes = array_map(fn (object $each) => $each::class, $middleware->getValue(app(FlareClient::class)->reporter));

        $requestInformation = array_filter(
            $classes,
            fn (string $class) => is_a($class, AddRequestInformation::class, allow_string: true),
        );

        $this->assertNotEmpty($requestInformation, 'Flare stopped collecting request information at all.');
        $this->assertContains(CensorSignedUrls::class, $classes);
        $this->assertGreaterThan(
            array_key_first($requestInformation),
            array_search(CensorSignedUrls::class, $classes, strict: true),
        );
    }

    /**
     * The statement is kept, the values are not. Under RLS every query this app
     * runs is full of customer phone numbers, names and message bodies, so an
     * error on a list screen would carry a page of them.
     */
    public function test_query_bindings_are_not_collected(): void
    {
        $this->assertFalse(config('flare.collects.queries.include_bindings'));
    }

    /**
     * The widest leak available here, and the reducers do not close it: a plain
     * string argument is sent as itself. `ChangePassword::handle($password)`
     * and `SendWhatsAppMessage::handle($to, $body)` are both on that list.
     */
    public function test_stack_frame_arguments_are_not_collected(): void
    {
        $this->assertArrayNotHasKey('stack_frame_arguments', config('flare.collects'));
    }

    /**
     * All three ship as `false` in the published stub. The cookie jar holds the
     * session cookie, which is a live credential; the session holds
     * `SupportSession`, the record of a support agent being inside a customer's
     * organization; the IP is personal data under the LGPD.
     */
    public function test_the_session_cookies_and_client_ip_are_censored(): void
    {
        $this->assertTrue(config('flare.censor.cookies'));
        $this->assertTrue(config('flare.censor.session'));
        $this->assertTrue(config('flare.censor.client_ips'));
    }

    /**
     * Confirmed on every support entry and on every password change, and absent
     * from the stub's list.
     */
    public function test_the_credential_fields_this_app_posts_are_censored(): void
    {
        $censored = config('flare.censor.body_fields');

        foreach (['password', 'current_password', 'access_token', 'code'] as $field) {
            $this->assertContains($field, $censored);
        }
    }

    /**
     * Spans are sampled from ordinary traffic rather than from failures, so
     * leaving tracing on ships a continuous tenth of every salesperson's
     * activity to answer a question nobody has asked yet.
     */
    public function test_tracing_is_off_until_somebody_turns_it_on(): void
    {
        $this->assertFalse(config('flare.trace'));
    }
}
