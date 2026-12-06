<?php

namespace Tests\Feature;

use App\Mail\SchedulerStalled;
use App\Support\SchedulerPulse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The watcher on the watchers.
 *
 * Everything else scheduled in this application reports by exception — it
 * writes only when it finds something — which is what makes a stopped cron
 * indistinguishable from a healthy week. These tests are about the one alarm
 * that has to fire on *absence*, and absence is the hardest thing to keep a
 * test honest about: a broken watcher and a working one both send nothing on
 * the happy path.
 */
class SchedulerPulseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        // Off by default in testing, which is correct for every other test in
        // the suite and useless here.
        config(['akop.scheduler.watch' => true, 'akop.ops_email' => 'ops@akop.example']);

        Route::middleware('web')->get('/_pulse-probe', fn () => 'ok');
    }

    public function test_a_fresh_pulse_is_not_stale(): void
    {
        $pulse = app(SchedulerPulse::class);

        $pulse->beat();

        $this->assertFalse($pulse->isStale());
    }

    public function test_it_goes_stale_once_the_schedule_stops_writing(): void
    {
        $pulse = app(SchedulerPulse::class);

        $pulse->beat();

        $this->travel(config('akop.scheduler.stale_after_minutes') + 1)->minutes();

        $this->assertTrue($pulse->isStale());
    }

    /**
     * A `cache:clear` and a scheduler that has never run both leave no pulse,
     * and they are opposite situations. Seeding lets the next window tell them
     * apart instead of paging somebody for a deploy.
     */
    public function test_a_missing_pulse_is_seeded_rather_than_reported(): void
    {
        $pulse = app(SchedulerPulse::class);

        $this->assertNull($pulse->lastBeat());
        $this->assertFalse($pulse->isStale());
        $this->assertNotNull($pulse->lastBeat());
    }

    /**
     * The trigger is every web request, so the throttle is not a nicety: without
     * it a stopped scheduler sends one message per page view and buries itself.
     */
    public function test_web_traffic_reports_a_stopped_scheduler_exactly_once(): void
    {
        Mail::fake();

        app(SchedulerPulse::class)->beat();
        $this->travel(config('akop.scheduler.stale_after_minutes') + 1)->minutes();

        $this->get('/_pulse-probe')->assertOk();
        $this->get('/_pulse-probe')->assertOk();
        $this->get('/_pulse-probe')->assertOk();

        Mail::assertSentCount(1);
        Mail::assertSent(
            SchedulerStalled::class,
            fn (SchedulerStalled $mail) => $mail->hasTo('ops@akop.example'),
        );
    }

    /**
     * The alarm rides on somebody's page load. If the watcher can fail that
     * request, it has cost more than the outage it was looking for.
     */
    public function test_a_healthy_schedule_is_silent_and_the_request_is_untouched(): void
    {
        Mail::fake();

        app(SchedulerPulse::class)->beat();

        $this->get('/_pulse-probe')->assertOk()->assertSee('ok');

        Mail::assertNothingSent();
    }

    /**
     * Queueing the alarm about the machinery, through the machinery, is how it
     * arrives never — the queue's own health is what is in question. This is the
     * one Mailable in the app that is deliberately not ShouldQueue.
     */
    public function test_the_alert_does_not_depend_on_the_queue(): void
    {
        $this->assertNotInstanceOf(
            ShouldQueue::class,
            new SchedulerStalled(now(), 30, 'production'),
        );
    }

    /**
     * A throttle left in place after recovery would swallow the *next* outage,
     * which is the one nobody is watching for any more.
     */
    public function test_a_recovered_schedule_can_raise_the_alarm_again(): void
    {
        Mail::fake();

        app(SchedulerPulse::class)->beat();
        $this->travel(config('akop.scheduler.stale_after_minutes') + 1)->minutes();
        $this->get('/_pulse-probe');

        // cron comes back, then dies again — still well inside the 24h throttle.
        app(SchedulerPulse::class)->beat();
        $this->travel(config('akop.scheduler.stale_after_minutes') + 1)->minutes();
        $this->get('/_pulse-probe');

        Mail::assertSentCount(2);
    }

    /**
     * The render is never exercised by `Mail::fake()`, so a broken Blade would
     * pass every assertion above.
     */
    public function test_the_alert_renders(): void
    {
        $body = (new SchedulerStalled(now()->subHours(3), 30, 'production'))->render();

        $this->assertStringContainsString('30 minutos', $body);
        $this->assertStringContainsString('schedule:run', $body);
    }

    public function test_it_stays_out_of_the_way_when_the_watch_is_off(): void
    {
        Mail::fake();
        config(['akop.scheduler.watch' => false]);

        app(SchedulerPulse::class)->beat();
        $this->travel(config('akop.scheduler.stale_after_minutes') + 1)->minutes();

        $this->get('/_pulse-probe')->assertOk();

        Mail::assertNothingSent();
    }
}
