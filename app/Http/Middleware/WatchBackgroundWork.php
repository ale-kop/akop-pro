<?php

namespace App\Http\Middleware;

use App\Support\LinkedDevicePulse;
use App\Support\Pulse;
use App\Support\QueuePulse;
use App\Support\SchedulerPulse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets ordinary web traffic notice that cron or the queue worker has stopped.
 *
 * On the `web` group rather than on a route, for the reason the rest of this
 * file's neighbours are: a rule listed per controller is a rule the next
 * controller does not have. Here it is also the point — the watcher wants the
 * *most* trafficked surface available, because its trigger is somebody using
 * the product.
 *
 * Both processes are read on the same request and alerted on separately. They
 * fail apart and for unrelated reasons: cron is a crontab line, the worker is a
 * supervised process, and an outage in one says nothing about the other. One
 * combined "background work stopped" message would send whoever is on call to
 * the wrong machine half the time.
 *
 * The cost is one cache read per pulse per request, and it never reaches the
 * database.
 */
class WatchBackgroundWork
{
    public function __construct(
        private readonly SchedulerPulse $scheduler,
        private readonly QueuePulse $queue,
        private readonly LinkedDevicePulse $linkedDevice,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Same rule as the usage meter's listeners: the watcher must never
        // break what it rides on. A monitoring check that 500s the salesperson's
        // dashboard has done more damage than the outage it was looking for.
        // `rescue()` reports, so the failure still reaches the log.
        //
        // One rescue around both, and not one each: what can throw in here is
        // the cache being unreachable, and that fails identically for the two.
        rescue(function (): void {
            foreach ([$this->scheduler, $this->queue, $this->linkedDevice] as $pulse) {
                $this->check($pulse);
            }
        });

        return $next($request);
    }

    private function check(Pulse $pulse): void
    {
        if (! $pulse->isWatched()) {
            return;
        }

        if ($pulse->isStale()) {
            $pulse->alertOnce();
        }
    }
}
