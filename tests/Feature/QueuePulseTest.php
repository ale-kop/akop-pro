<?php

namespace Tests\Feature;

use App\Mail\QueueStalled;
use App\Mail\SchedulerStalled;
use App\Support\QueuePulse;
use App\Support\SchedulerPulse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The alarm for the other background process.
 *
 * The scheduler has had one of these since the cron line went missing in
 * production and nothing said so for weeks. The queue had nothing equivalent,
 * and its version of the outage is worse: a stopped worker leaves a conversation
 * read on `pending`, the screen polls a result that will never be written, and the
 * customer watches it happen while the log stays empty — because a worker that is
 * not running never throws.
 *
 * These tests are about absence, which is the hardest thing to keep honest: a
 * broken watcher and a working one both send nothing on the happy path.
 */
class QueuePulseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        // Off by default in testing, which is right for every other test in the
        // suite and useless here.
        config(['akop.queue.watch' => true, 'akop.ops_email' => 'ops@akop.example']);

        Route::middleware('web')->get('/_queue-probe', fn () => 'ok');
    }

    /**
     * The wiring *is* the risk here. Every assertion below would pass against a
     * pulse nothing ever writes — `beat()` called by hand in a test proves the
     * class, not that a worker feeds it. This fires the event the worker's
     * daemon loop actually dispatches.
     */
    public function test_the_worker_loop_is_what_writes_the_beat(): void
    {
        $pulse = app(QueuePulse::class);

        $this->assertNull($pulse->lastBeat());

        $this->loop();

        $this->assertNotNull($pulse->lastBeat());
    }

    /**
     * `daemonShouldRun()` dispatches Looping through `until()` and reads a
     * `false` from any listener as "pause this worker". A monitoring hook that
     * stops the process it monitors is the one bug this listener could have that
     * nothing else in the suite would catch — the queue would simply go quiet,
     * which is exactly the symptom the pulse exists to report.
     */
    public function test_the_beat_can_never_pause_the_worker(): void
    {
        $this->assertNotFalse(Event::until(new Looping('redis', 'default')));
    }

    /**
     * An unreachable cache must not take the worker down with it.
     */
    public function test_a_failing_cache_does_not_break_the_loop(): void
    {
        Cache::shouldReceive('forever')->andThrow(new \RuntimeException('redis is gone'));
        Cache::shouldReceive('forget')->andThrow(new \RuntimeException('redis is gone'));

        $this->assertNotFalse(Event::until(new Looping('redis', 'default')));
    }

    public function test_a_fresh_pulse_is_not_stale(): void
    {
        $pulse = app(QueuePulse::class);

        $pulse->beat();

        $this->assertFalse($pulse->isStale());
    }

    public function test_it_goes_stale_once_the_worker_stops_looping(): void
    {
        $pulse = app(QueuePulse::class);

        $this->loop();

        $this->travel(config('akop.queue.stale_after_minutes') + 1)->minutes();

        $this->assertTrue($pulse->isStale());
    }

    /**
     * A `cache:clear` and a worker that has never run both leave no pulse, and
     * they are opposite situations. Seeding lets the next window tell them apart
     * instead of paging somebody for a deploy.
     */
    public function test_a_missing_pulse_is_seeded_rather_than_reported(): void
    {
        $pulse = app(QueuePulse::class);

        $this->assertNull($pulse->lastBeat());
        $this->assertFalse($pulse->isStale());
        $this->assertNotNull($pulse->lastBeat());
    }

    /**
     * The trigger is every web request, so the throttle is not a nicety: without
     * it a stopped worker sends one message per page view and buries itself.
     */
    public function test_web_traffic_reports_a_stopped_worker_exactly_once(): void
    {
        Mail::fake();

        $this->loop();
        $this->travel(config('akop.queue.stale_after_minutes') + 1)->minutes();

        $this->get('/_queue-probe')->assertOk();
        $this->get('/_queue-probe')->assertOk();
        $this->get('/_queue-probe')->assertOk();

        Mail::assertSentCount(1);
        Mail::assertSent(
            QueueStalled::class,
            fn (QueueStalled $mail) => $mail->hasTo('ops@akop.example'),
        );
    }

    /**
     * The two processes fail apart and for unrelated reasons — a crontab line
     * and a supervised process. One request reads both, and a stopped worker
     * must not be reported as a stopped scheduler, or whoever is on call goes
     * looking in the wrong place.
     */
    public function test_a_stopped_worker_does_not_report_the_scheduler(): void
    {
        Mail::fake();
        config(['akop.scheduler.watch' => true]);

        // cron is alive and beating; only the worker has stopped.
        app(SchedulerPulse::class)->beat();
        $this->loop();
        $this->travel(config('akop.queue.stale_after_minutes') + 1)->minutes();
        app(SchedulerPulse::class)->beat();

        $this->get('/_queue-probe')->assertOk();

        Mail::assertSent(QueueStalled::class);
        Mail::assertNotSent(SchedulerStalled::class);
    }

    /**
     * The alarm rides on somebody's page load. If the watcher can fail that
     * request, it has cost more than the outage it was looking for.
     */
    public function test_a_healthy_queue_is_silent_and_the_request_is_untouched(): void
    {
        Mail::fake();

        $this->loop();

        $this->get('/_queue-probe')->assertOk()->assertSee('ok');

        Mail::assertNothingSent();
    }

    /**
     * Queueing the alarm about the queue, through the queue, is how it arrives
     * never.
     */
    public function test_the_alert_does_not_depend_on_the_queue(): void
    {
        $this->assertNotInstanceOf(
            ShouldQueue::class,
            new QueueStalled(now(), 15, 'production'),
        );
    }

    /**
     * A throttle left in place after recovery would swallow the *next* outage,
     * which is the one nobody is watching for any more.
     */
    public function test_a_recovered_worker_can_raise_the_alarm_again(): void
    {
        Mail::fake();

        $this->loop();
        $this->travel(config('akop.queue.stale_after_minutes') + 1)->minutes();
        $this->get('/_queue-probe');

        // The worker comes back, then dies again — still well inside the 24h
        // throttle.
        $this->loop();
        $this->travel(config('akop.queue.stale_after_minutes') + 1)->minutes();
        $this->get('/_queue-probe');

        Mail::assertSentCount(2);
    }

    /**
     * The render is never exercised by `Mail::fake()`, so a broken Blade would
     * pass every assertion above.
     */
    public function test_the_alert_renders(): void
    {
        $body = (new QueueStalled(now()->subHours(3), 15, 'production'))->render();

        $this->assertStringContainsString('15 minutos', $body);
        $this->assertStringContainsString('queue:work', $body);
    }

    public function test_it_stays_out_of_the_way_when_the_watch_is_off(): void
    {
        Mail::fake();
        config(['akop.queue.watch' => false]);

        app(QueuePulse::class)->beat();
        $this->travel(config('akop.queue.stale_after_minutes') + 1)->minutes();

        $this->get('/_queue-probe')->assertOk();

        Mail::assertNothingSent();
    }

    /**
     * One pass of the worker's daemon loop, as `daemonShouldRun()` dispatches
     * it.
     */
    private function loop(): void
    {
        Event::until(new Looping('redis', 'default'));
    }
}
