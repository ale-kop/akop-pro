<?php

namespace App\Actions\LinkedDevice;

use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\Sidecar;

/**
 * Removes a device from the seller's phone and ends it.
 *
 * The outcome is recorded as the sidecar reports it, because the three ways
 * an unlink is confirmed are not the same fact (direct-connection/README.md, "Session lifecycle"):
 * `result` and `stream_401` mean the phone no longer lists the device;
 * `unconfirmed` and `not_attempted` mean the seller should remove it there
 * by hand. Runs inside the device's tenant.
 */
class UnlinkLinkedDevice
{
    public function __construct(
        private readonly Sidecar $sidecar,
        private readonly SyncLinkedDevice $sync,
    ) {}

    public function handle(WhatsappLinkedDevice $device, string $reason = 'unlinked'): string
    {
        $outcome = $this->sidecar->unlink($device->id);

        // The trail first, so the unlink's own event is in it, then the end.
        $this->sync->handle($device);
        $device->refresh()->end('us', $reason);
        $device->confirmUnlink($outcome);

        return $outcome;
    }
}
