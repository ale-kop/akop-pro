<?php

use App\Support\Flare\CensorSignedUrls;
use Monolog\Level;
use Spatie\FlareClient\Enums\CollectType;
use Spatie\FlareClient\Recorders\QueryRecorder\QueryRecorder;
use Spatie\FlareClient\Sampling\RateSampler;
use Spatie\LaravelFlare\FlareConfig;
use Spatie\LaravelFlare\Senders\LaravelHttpSender;

/*
|--------------------------------------------------------------------------
| Error reporting — and what is deliberately withheld from it
|--------------------------------------------------------------------------
|
| Flare is the answer to a gap this app had from the start: a job that throws
| on a worker is invisible until somebody runs `queue:failed` by hand.
|
| Everything below that differs from the published stub is a *subtraction*, and
| every one of them is the same decision the rest of this codebase already
| makes: `superadmin_audit_log` records the keys of what was submitted and
| never the values, because the table is read by staff and values would copy
| customer data out of the tenant that owns it. An exception report is that
| table with a third party attached. This application holds Brazilian
| customers' phone numbers, their WhatsApp conversations and what was inferred
| from them — none of it needs to leave the country to tell us a job threw a
| TypeError.
|
| What Flare does *not* cover, so that nobody reads a green dashboard as
| health: it sees thrown exceptions. The worst failure mode documented in this
| repo is silent — a job that runs without entering its tenant gets null from
| find() and zero rows from update(), with no exception and nothing in the log.
| And a scheduled command that stops running altogether throws nothing at all,
| which is exactly the blind spot `akop:phone-duplicates --mail` sits in: it
| only writes when it finds something, so a dead scheduler and a clean database
| produce identical silence. Flare has **no** cron/heartbeat monitoring, which
| is why `SchedulerPulse` exists: cron writes a pulse every minute and ordinary
| web traffic reads it, two clocks neither of which is cron's alone.
|
| `php artisan flare:test` reports two ❌ against this configuration, and both
| are correct. **Do not fix them.** It tests every feature Flare offers rather
| than the ones this application asked for:
|
|   ❌ Tracing is disabled                     — deliberate, see 'trace' below
|   ❌ No logging channel with the flare driver — deliberate, see 'log' below
|
| Turning either green undoes a decision made about customer data, quietly and
| from a direction nobody reviews: tracing would ship a continuous tenth of
| every salesperson's ordinary activity, and a `flare` log channel would ship
| every Log:: call this app writes, including the organization names and
| phone_number_id that `CheckWhatsAppTokens` records at warning level.
|
| The line that *must* stay green is `🐛 Error sent to Flare`. It shipped red —
| `Flare::handles($exceptions)` was missing from bootstrap/app.php and nothing
| was ever reported — and the only reason that was noticed is somebody running
| this command on the server. The daemon warning is a performance suggestion,
| declined: it is another supervised process to avoid a synchronous POST on a
| request that is already failing. Lower `sender.config.timeout` instead if the
| 10s ceiling ever matters.
|
*/

return [

    'key' => env('FLARE_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Collects
    |--------------------------------------------------------------------------
    |
    | Two subtractions from the default set, both about data rather than noise.
    |
    */

    'collects' => FlareConfig::defaultCollects(
        ignore: [
            /*
             * Stack frame arguments — the values every function on the stack
             * was called with, forced on via zend.exception_ignore_args.
             *
             * This is the single widest leak available in this application, and
             * the reducers do not close it: they summarise models, collections
             * and views, while a plain string argument is sent as itself. An
             * exception anywhere below `ChangePassword::handle($password)` puts
             * a live credential in the report; anywhere below
             * `SendWhatsAppMessage::handle($to, $body)` puts a
             * customer's number and the message we sent them.
             *
             * The project's own rule is that nobody but the account holder ever
             * sees a password — an administrator cannot set one, by design.
             * Shipping one to an error tracker because a queue job threw would
             * undo that quietly, and from a direction nobody would think to
             * check.
             */
            CollectType::StackFrameArguments,
        ],
        extra: [
            /*
             * Queries are kept — knowing which statement threw is most of a
             * database bug — but their bindings are not. `include_bindings`
             * ships the *values*: with RLS in play the statements this app runs
             * are full of customer phone numbers, names and message bodies, and
             * an error in a list screen would carry a page of them.
             *
             * The parameterised SQL alone still names the table, the columns
             * and the shape of the failure.
             */
            CollectType::Queries->value => [
                'include_bindings' => false,
                'with_traces' => QueryRecorder::DEFAULT_WITH_TRACES,
                'with_errors' => QueryRecorder::DEFAULT_WITH_ERRORS,
                'max_items_with_errors' => QueryRecorder::DEFAULT_MAX_ITEMS_WITH_ERRORS,
                'find_origin' => QueryRecorder::DEFAULT_FIND_ORIGIN,
                'find_origin_threshold' => QueryRecorder::DEFAULT_FIND_ORIGIN_THRESHOLD,
            ],

            /*
             * Log entries leading up to an error, raised from Info to Warning.
             *
             * Not volume — relevance in the presence of tenant data. The lines
             * this app writes at warning and above are about *our* plumbing
             * (`CheckWhatsAppTokens` naming an organization and a
             * phone_number_id), which is what an error needs for context.
             * Info and debug are where incidental customer data accumulates,
             * and it accumulates without anybody deciding to send it.
             */
            CollectType::LogsWithErrors->value => [
                'minimal_level' => Level::Warning,
            ],

            /*
             * `censor.body_fields` below never reaches the raw URL. See
             * CensorSignedUrls — in this app a signature is the credential, and
             * it cannot be revoked once it is in somebody's screenshot.
             */
            CollectType::FlareMiddleware->value => [
                'flare_middleware' => [
                    CensorSignedUrls::class => [],
                ],
            ],
        ],
    ),

    /*
    |--------------------------------------------------------------------------
    | Censor data
    |--------------------------------------------------------------------------
    |
    | `body_fields` is matched against the request body *and* the parsed query
    | parameters, so a field listed here is covered whichever way it arrived.
    |
    */

    'censor' => [
        'body_fields' => [
            'password',
            'password_confirmation',

            // Confirmed per support entry, and again on every password change.
            'current_password',

            // Embedded Signup hands back a short-lived code that is exchanged
            // for a WABA token; the token itself passes through the same
            // request shape. Either one in a report is somebody else's
            // WhatsApp account.
            'code',
            'access_token',
            'token',
        ],
        'headers' => [
            'API-KEY',
            'Authorization',
            'Cookie',
            'Set-Cookie',
            'X-CSRF-TOKEN',
            'X-XSRF-TOKEN',
        ],

        /*
         * All three default to false in the published stub, and all three are
         * turned on here.
         *
         * The cookie jar carries the Laravel session cookie, which is a live
         * credential: a report holding one is a report anybody with Flare
         * access can sign in with. Censoring the `Cookie` *header* above does
         * not cover it — the parsed bag is a separate attribute.
         *
         * The session is worse rather than merely equal, because of what this
         * app keeps in it: `SupportSession` is the record of a support agent
         * being inside a customer's organization, time-boxed and re-checked
         * every request. It is the last thing that should be reconstructable
         * from an error report.
         *
         * The client IP is personal data under the LGPD, and this is a
         * Brazil-only product.
         */
        'client_ips' => true,
        'cookies' => true,
        'session' => true,
    ],

    'sender' => [
        'class' => LaravelHttpSender::class,
        'config' => [
            'timeout' => 10,
        ],
    ],

    /*
     * Off in `local`, on everywhere else.
     *
     * The switch used to be the key alone, which works right up until somebody
     * pastes the production key into a local `.env` to try something — and then
     * every exception a developer causes on purpose lands in the dashboard the
     * on-call person reads, stamped `stage: local`. That happened, and the
     * dashboard is exactly where it is most expensive: the noise arrives while
     * somebody is trying to read signal.
     *
     * `local` and not `! production` on purpose. The suite runs as `testing`
     * with a deliberately fake key, and `ErrorReportingTest` asserts a report is
     * still *built* there — that test exists because the wiring was silently
     * absent once, and turning reporting off in `testing` would disable the only
     * thing that notices it coming back.
     *
     * `FLARE_REPORT=true` locally when you are working on the reporting itself.
     */
    'report' => env('FLARE_REPORT', env('APP_ENV') !== 'local'),

    'report_error_levels' => null,

    'overridden_groupings' => [
        // Illuminate\Http\Client\ConnectionException::class => Spatie\FlareClient\Enums\OverriddenGrouping::ExceptionMessageAndClass,
    ],

    'enable_share_button' => true,

    /*
    |--------------------------------------------------------------------------
    | Trace
    |--------------------------------------------------------------------------
    |
    | Off, unlike the stub, and not because tracing is unwelcome.
    |
    | A trace is sampled from *ordinary* traffic — 10% of all requests by
    | default — where an error report is only ever produced by something going
    | wrong. That inverts the bargain: the errors are worth their data because
    | there are few of them and each one buys a fix, while spans would send a
    | continuous tenth of every salesperson's activity to answer a performance
    | question nobody has asked yet.
    |
    | Turn it on the day there is a slow page to explain, deliberately, with the
    | sampler rate chosen for that question.
    |
    */

    'trace' => env('FLARE_TRACE', false),

    'sampler' => [
        'class' => RateSampler::class,
        'config' => [
            'rate' => env('FLARE_SAMPLER_RATE', 0.1),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Log
    |--------------------------------------------------------------------------
    |
    | Left off (the stub's default). This is the *standalone* log stream —
    | every entry the app writes, error or not. Logs that give an exception its
    | context already arrive with the report, through LogsWithErrors above,
    | which is the half worth having.
    |
    */

    'log' => env('FLARE_LOG', false),

    'minimal_log_level' => null,
];
