<?php

namespace App\Support;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * A background process that has to prove it is still alive.
 *
 * **A dead process cannot report its own death.** Every check written so far
 * runs *inside* one of them, so it stops at the same moment the thing it
 * watches does: `akop:phone-duplicates --mail` only writes when it finds
 * something, and silence from a dead cron is byte-identical to silence from a
 * clean database. An error tracker does not close this either — neither a
 * command that never starts nor a worker that is not running throws anything.
 *
 * So the watcher needs a clock that is not the watched process's own. Both
 * subclasses borrow the same one: the application's web traffic, which arrives
 * because salespeople are using the product, and which `WatchBackgroundWork`
 * reads on ordinary requests. The pair is independent — whichever side dies,
 * the other is still running.
 *
 * What it deliberately does not cover: a machine that is fully down produces no
 * traffic and therefore no alert. That case needs no alert. An app nobody can
 * open announces itself within minutes, and loudly. The silent failure is
 * precisely the other one — the app serving perfectly while nothing scheduled
 * has run, or nothing queued has been picked up, for a week.
 *
 * The subclasses differ only in what writes the beat, how long silence is
 * allowed to last and what the message says. Everything below is shared on
 * purpose: seeding, the staleness window and above all the throttle are the
 * parts that are wrong in the same way when they are wrong, and a second copy
 * of them would be found to have drifted only during an outage.
 */
abstract class Pulse
{
    /**
     * Whether this pulse is being watched at all.
     *
     * Off in local and testing, where there is no cron and no supervised worker
     * to watch and the alarm would be the only thing this ever sent.
     */
    abstract public function isWatched(): bool;

    /**
     * How long silence is allowed to last before it counts as an outage.
     */
    abstract public function staleAfter(): int;

    abstract protected function cacheKey(): string;

    abstract protected function alertKey(): string;

    abstract protected function realertAfter(): int;

    /**
     * Written in Portuguese: this line is read by whoever is on call, in the
     * same log as everything else the product writes.
     */
    abstract protected function logMessage(): string;

    abstract protected function alertMail(?Carbon $lastBeat): Mailable;

    /**
     * Written by the process being watched, as often as it can.
     *
     * Deliberately not restricted to one server: the pulse is not work to
     * divide, it is a sign of life, and on more than one machine *any* live
     * process should keep it fresh. Restricting it to one would make that
     * machine the single point of failure for the alarm about the others.
     */
    public function beat(): void
    {
        Cache::forever($this->cacheKey(), now()->toIso8601String());

        // Clearing the alert here rather than on a timer is what makes a second
        // outage next month reportable: left in place, the day-long throttle
        // started during the first one would silently swallow it.
        $this->recover();
    }

    public function lastBeat(): ?Carbon
    {
        $beat = Cache::get($this->cacheKey());

        return $beat ? Carbon::parse($beat) : null;
    }

    /**
     * A missing pulse is seeded, never reported.
     *
     * With no entry there is nothing to compare against, and the two situations
     * that produce one are opposites: a cache that was just flushed (or a first
     * deploy) is healthy, and a process that has never run is not. Writing
     * `now()` makes the *next* window decide between them — a live process
     * overwrites this within seconds, and a dead one leaves it to go stale on
     * schedule. Alarming immediately would page somebody for every
     * `cache:clear`.
     */
    public function isStale(): bool
    {
        $beat = $this->lastBeat();

        if ($beat === null) {
            $this->beat();

            return false;
        }

        return $beat->lt(now()->subMinutes($this->staleAfter()));
    }

    /**
     * Writes to operations at most once a day while the process is down.
     *
     * The throttle is the whole reason this is not simply a mail call in the
     * middleware: the trigger is *every web request*, so an unthrottled version
     * would send thousands of identical messages in the first minute and bury
     * the one that mattered — the failure mode this project keeps refusing.
     *
     * `Cache::add` is the lock and the record in one atomic operation, so two
     * requests arriving together cannot both win it.
     */
    public function alertOnce(): void
    {
        if (! Cache::add($this->alertKey(), true, now()->addHours($this->realertAfter()))) {
            return;
        }

        $beat = $this->lastBeat();

        Log::critical($this->logMessage(), [
            'last_beat' => $beat?->toIso8601String(),
            'stale_after_minutes' => $this->staleAfter(),
        ]);

        $to = config('akop.ops_email');

        if (blank($to)) {
            return;
        }

        Mail::to($to)->send($this->alertMail($beat));
    }

    /**
     * Clears the alert once a pulse comes back, so a second outage next month is
     * reported instead of being swallowed by a day-long throttle that started
     * during the first one.
     */
    public function recover(): void
    {
        Cache::forget($this->alertKey());
    }
}
