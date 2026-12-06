<?php

namespace App\Actions\LinkedDevice;

use App\Jobs\UnlinkLinkedDeviceFromPhone;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;

/**
 * Ends a person's direct-connection devices because something took their handset away
 * from them: removal from the team (which a change of organization goes
 * through), unpairing, or the number moving to another account.
 *
 * Each device is ended **inside its owner's own organization**: the callers
 * stand in whichever tenant the cause happened in — `PairSellerNumber::bind()`
 * in the account that just claimed the number — and RLS would hide the old
 * owner's device from there. That is the case direct-connection/README.md calls out ("Session lifecycle"): a handset
 * re-paired to user B leaving user A's session linked to the same WhatsApp,
 * reading B's messages into A's organization.
 *
 * Ends in the caller's transaction; the unlink on the phone is queued after
 * commit, so a rolled-back removal unlinks nothing.
 */
class EndLinkedDevices
{
    public function forUser(User $user, string $reason, ?string $keepingNumber = null): void
    {
        Tenancy::runFor($user->organization_id, function () use ($user, $reason, $keepingNumber) {
            $devices = WhatsappLinkedDevice::live()->where('user_id', $user->getKey())->get();

            foreach ($devices as $device) {
                // A re-pair of the same handset under another spelling is not
                // a change of handset.
                if ($keepingNumber !== null && PhoneNumber::matches($device->phone, $keepingNumber)) {
                    continue;
                }

                $device->end('us', $reason);
                $device->record('ended', ['by' => 'us', 'reason' => $reason]);

                UnlinkLinkedDeviceFromPhone::dispatch($device->organization_id, $device->id)->afterCommit();
            }
        });
    }
}
