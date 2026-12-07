<?php

namespace App\Support;

use App\Mail\QueueStalled;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;

/**
 * Whether a queue worker is still picking jobs up.
 *
 * The scheduler had this and the queue did not, which is the asymmetry this
 * closes. The reasoning is identical and lives in {@see Pulse}; what is worth
 * writing down here is why the queue's version of the failure is the worse of
 * the two.
 *
 * A stopped cron is invisible because the commands it runs only speak when they
 * find something. A stopped worker is invisible in a louder way: the customer
 * *sees* it and still nobody is told. `AnalyzeConversationHistory` leaves its
 * record on `pending`, `poll-slot.js` goes on asking for a result every three seconds,
 * and the salesperson watches a screen that is waiting for a process that no
 * longer exists. The log stays empty throughout, because nothing threw.
 *
 * The beat is written from `Queue::looping` (see `AppServiceProvider`), which
 * fires on every pass of the worker's daemon loop — including the passes where
 * the queue is empty and it is about to sleep. That is what makes this a
 * liveness signal and not a throughput one: it stops when the *process* stops,
 * not when the work runs out.
 */
class QueuePulse extends Pulse
{
    private const PULSE = 'queue:last-tick';

    private const ALERTED = 'queue:stalled-alert';

    public function isWatched(): bool
    {
        return (bool) config('akop.queue.watch');
    }

    public function staleAfter(): int
    {
        return (int) config('akop.queue.stale_after_minutes');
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
        return (int) config('akop.queue.realert_after_hours');
    }

    protected function logMessage(): string
    {
        return 'Nenhum worker da fila está processando';
    }

    protected function alertMail(?Carbon $lastBeat): Mailable
    {
        return new QueueStalled(
            lastBeatAt: $lastBeat,
            staleMinutes: $this->staleAfter(),
            environment: app()->environment(),
        );
    }
}
