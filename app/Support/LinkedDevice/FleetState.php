<?php

namespace App\Support\LinkedDevice;

use App\Mail\LinkedDeviceFleetStopped;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Whether the direct connection is taking new connections, as Laravel knows it.
 *
 * Two things stop the channel and only one of them is Laravel's own: the
 * config switch (`akop.direct.enabled`). The other is a fleet stop,
 * which the sidecar decides and keeps in its own registry. `direct:drain`
 * already asks the sidecar for its fleet on every pass; `record()` keeps what
 * it said, for a little longer than a pass, so the setup flow can answer
 * "pausada" instead of offering a pairing the sidecar would refuse.
 *
 * The direct connection is the only way to connect a new number, so a stop is no longer a
 * channel going quiet beside another one — it is nobody new getting in. That
 * is why the stop is mailed, once per stop, and not left to the trail: by
 * exception, like every check here, and not queued, for the reason every stall
 * alert gives (AGENTS.md, "Nothing running in the background can report its
 * own death").
 *
 * A cold cache reads as running. The sidecar being down is the pulse's alarm
 * (`LinkedDevicePulse`), and the pairing refusal already says what to do.
 */
class FleetState
{
    private const KEY = 'linked-device:fleet-state';

    private const ALERTED = 'linked-device:fleet-stop-alerted';

    /** A few passes of the drain; a stale "stopped" outliving a resume by more is worse than a cold read. */
    private const TTL_SECONDS = 120;

    /** @param  array{stopped?: array{stopped?: bool, reason?: string|null, at?: int|null}}  $fleet  the sidecar's `GET /fleet` */
    public function record(array $fleet): void
    {
        $stopped = (bool) ($fleet['stopped']['stopped'] ?? false);
        $reason = $fleet['stopped']['reason'] ?? null;

        Cache::put(self::KEY, ['stopped' => $stopped, 'reason' => $reason], self::TTL_SECONDS);

        if (! $stopped) {
            Cache::forget(self::ALERTED);

            return;
        }

        if (Cache::add(self::ALERTED, true, now()->addDays(30))) {
            Log::error('Conexão direta: frota parada', ['reason' => $reason]);

            rescue(function () use ($reason) {
                $to = config('akop.ops_email');
                if (filled($to)) {
                    Mail::to($to)->send(new LinkedDeviceFleetStopped($reason, app()->environment()));
                }
            });
        }
    }

    public function stopped(): bool
    {
        return (bool) (Cache::get(self::KEY)['stopped'] ?? false);
    }

    /** Whether a new person may pair now: the switch on and the fleet running. */
    public function acceptsPairing(): bool
    {
        return (bool) config('akop.direct.enabled') && ! $this->stopped();
    }
}
