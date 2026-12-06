<?php

namespace App\Support;

use App\Mail\SchedulerStalled;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;

/**
 * Whether cron is still running this application's schedule.
 *
 * The shape of the argument — a dead process cannot report its own death, so
 * the watcher needs a clock the watched process does not own — is written once
 * in {@see Pulse}, which this shares with {@see QueuePulse}. What is specific
 * here is only the writer and the window: `Schedule::call()` writes the beat
 * every minute, and thirty minutes of silence is thirty missed beats in a row,
 * which is no longer a hiccup.
 *
 * Not tighter than thirty on purpose. A deploy, a slow queue drain or a minute
 * cron simply missed under load are all normal, and a watcher that cries at the
 * first missed beat gets muted long before the real outage.
 */
class SchedulerPulse extends Pulse
{
    private const PULSE = 'scheduler:last-tick';

    private const ALERTED = 'scheduler:stalled-alert';

    public function isWatched(): bool
    {
        return (bool) config('akop.scheduler.watch');
    }

    public function staleAfter(): int
    {
        return (int) config('akop.scheduler.stale_after_minutes');
    }

    protected function cacheKey(): string
    {
        return self::PULSE;
    }

    protected function alertKey(): string
    {
        return self::ALERTED;
    }

    protected function realertAfter(): int
    {
        return (int) config('akop.scheduler.realert_after_hours');
    }

    protected function logMessage(): string
    {
        return 'O agendador parou de rodar';
    }

    protected function alertMail(?Carbon $lastBeat): Mailable
    {
        return new SchedulerStalled(
            lastBeatAt: $lastBeat,
            staleMinutes: $this->staleAfter(),
            environment: app()->environment(),
        );
    }
}
