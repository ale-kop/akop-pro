<?php

namespace Tests\Feature;

use Exception;
use Spatie\FlareClient\Flare as FlareClient;
use Tests\TestCase;

/**
 * That an exception handed to `report()` actually reaches Flare.
 *
 * `FlareReportingTest` covers what a report must not carry. This covers the
 * prior question that one silently assumed: that a report is produced at all.
 *
 * The integration shipped with `Flare::handles($exceptions)` missing from
 * `bootstrap/app.php`, so nothing was ever reported. Installing the package,
 * publishing its config and setting `FLARE_KEY` do none of that on their own —
 * the service provider wires the error page and the tracer, never the
 * reportable callback. Every symptom pointed away from it: the config
 * resolved, `flare:test` answered "✅ Flare key specified", and the dashboard
 * was reachable and empty. An error tracker with nothing in it looks exactly
 * like an application with no errors.
 *
 * **The assertion is `sentReports`, not an HTTP call**, and that is the whole
 * design of this test. Flare decides *when* to transmit from its lifecycle
 * stage, and a suite never reaches the stage that flushes — so an
 * `Http::assertSent()` here would fail against perfectly working code and
 * teach somebody to delete it. `sentReports` is incremented the moment a
 * report is built and handed to the transport, which is precisely the step
 * that was missing.
 */
class ErrorReportingTest extends TestCase
{
    /**
     * A laptop must not report into the dashboard somebody is on call for.
     *
     * The switch used to be the key alone, and a production key pasted into a
     * local `.env` to try something put `stage: local` exceptions — hundreds of
     * them thrown on purpose — next to real ones. It cost nothing until the
     * week somebody needed to read that list.
     *
     * `testing` stays on deliberately: the suite runs with a fake key and the
     * test above asserts a report is still *built*, which is the only thing
     * that would notice the wiring going missing again.
     */
    public function test_reporting_is_off_in_local_and_on_everywhere_else(): void
    {
        $this->assertFalse($this->flareConfigFor('local')['report']);
        $this->assertTrue($this->flareConfigFor('testing')['report']);
        $this->assertTrue($this->flareConfigFor('production')['report']);
    }

    /**
     * Re-evaluates config/flare.php under a given APP_ENV. The file reads
     * `env()` at boot, so the branch this covers cannot be reached by setting
     * config values on the running application.
     *
     * @return array<string, mixed>
     */
    private function flareConfigFor(string $environment): array
    {
        $previous = $_ENV['APP_ENV'] ?? null;

        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $environment;
        putenv("APP_ENV={$environment}");

        try {
            return require config_path('flare.php');
        } finally {
            if ($previous === null) {
                unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
                putenv('APP_ENV');
            } else {
                $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $previous;
                putenv("APP_ENV={$previous}");
            }
        }
    }

    public function test_an_exception_is_reported_to_flare(): void
    {
        $flare = app(FlareClient::class);

        $this->assertCount(0, $flare->sentReports->all());

        report(new Exception('a customer-visible failure'));

        $this->assertCount(1, $flare->sentReports->all());
    }

    /**
     * Not housekeeping: `.env` in this project holds a production key, and
     * hundreds of tests here throw on purpose. `phpunit.xml` pins a fake one so
     * the suite cannot inherit it.
     *
     * Fake rather than empty. An empty key makes Flare skip reporting
     * altogether, which would switch off the wiring the test above exists to
     * prove — and switch it off silently, leaving a green suite asserting
     * nothing. That trap is the same one that produced this file.
     */
    public function test_the_suite_does_not_carry_a_real_key(): void
    {
        $this->assertSame('phpunit-not-a-real-key', config('flare.key'));
    }
}
