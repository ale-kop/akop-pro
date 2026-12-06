<?php

namespace App\Jobs;

use App\Actions\LinkedDevice\UnlinkLinkedDevice;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Asks the sidecar to remove a device Laravel has already ended.
 *
 * Laravel decides `ended` first and the sidecar catches up (direct-connection/README.md,
 * "Session lifecycle"): the cause — a member removed, a handset re-paired — ends the
 * row in its own transaction, and this follows after commit. So a removed
 * seller's WhatsApp stops counting the moment of removal even while the
 * sidecar is down, and this keeps trying for a day until it is back.
 *
 * The organization travels in the payload and both `handle()` and `failed()`
 * enter it, because the worker has no tenant (AGENTS.md).
 */
class UnlinkLinkedDeviceFromPhone implements ShouldQueue
{
    use Queueable;

    // The sidecar may have to reconnect a paused session before it can ask
    // (up to 30 s) and then wait for the server's answer (up to 20 s).
    public int $timeout = 90;

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $deviceId,
    ) {}

    public function handle(UnlinkLinkedDevice $unlink): void
    {
        Tenancy::runFor($this->organizationId, function () use ($unlink) {
            $device = WhatsappLinkedDevice::find($this->deviceId);

            if ($device && $device->unlink_outcome === null) {
                $unlink->handle($device, $device->end_reason ?? 'unlinked');
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        Tenancy::runFor($this->organizationId, function () {
            // The seller is told to remove it on the phone; this is the record
            // that they had to.
            WhatsappLinkedDevice::find($this->deviceId)?->record('unlink_failed');
        });
    }
}
