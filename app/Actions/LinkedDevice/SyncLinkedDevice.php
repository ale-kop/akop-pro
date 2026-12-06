<?php

namespace App\Actions\LinkedDevice;

use App\Exceptions\LinkedDeviceAlarm;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\Sidecar;
use Illuminate\Support\Carbon;

/**
 * Copies what the sidecar knows about one device into Laravel: its trail
 * (each event once, by its sequence number) and its current status.
 *
 * Laravel decides `ended` and the sidecar catches up, never the other way
 * round: an ended row is never revived by a status the sidecar reports later
 * — a sidecar that has not yet heard about a removal keeps saying
 * "connected" until it does (direct-connection/README.md, "Session lifecycle"). Runs inside the
 * device's tenant.
 */
class SyncLinkedDevice
{
    public function __construct(private readonly Sidecar $sidecar) {}

    public function handle(WhatsappLinkedDevice $device): void
    {
        $before = $device->events_read_seq;

        foreach ($this->sidecar->events($device->id, $device->events_read_seq) as $event) {
            $device->record(
                $event['type'],
                $event['data'] ?? [],
                isset($event['data']['code']) ? (int) $event['data']['code'] : null,
                (int) $event['seq'],
                Carbon::createFromTimestampMs($event['at'], config('app.timezone')),
            );
            $device->events_read_seq = max($device->events_read_seq, (int) $event['seq']);

            // By exception, like every check here: only what needs a person.
            if (in_array($event['type'], LinkedDeviceAlarm::TYPES, true) && (int) $event['seq'] > $before) {
                report(LinkedDeviceAlarm::from($device->id, $event['type'], $event['data'] ?? []));
            }
        }

        $state = $this->sidecar->device($device->id);
        $device->save();

        if ($device->isEnded()) {
            return;
        }

        if (($state['status'] ?? null) === WhatsappLinkedDevice::STATUS_ENDED) {
            $device->end($state['endedBy'] ?? 'system', $state['reason'] ?? null, $state['unlinkOutcome'] ?? null);

            return;
        }

        $at = fn (?int $ms) => $ms ? Carbon::createFromTimestampMs($ms, config('app.timezone')) : null;

        $status = in_array($state['status'] ?? null, WhatsappLinkedDevice::SIDECAR_STATUSES, true) ? $state['status'] : null;

        // Outside the filter below, so it clears: the sidecar keeps a session's
        // last reason after it resumes, and only a stopped device has one.
        if ($status !== null) {
            $device->stop_reason = in_array($status, WhatsappLinkedDevice::STOPPED_STATUSES, true) ? ($state['reason'] ?? null) : null;
        }

        $device->update(array_filter([
            'status' => $status,
            'platform' => $state['platform'] ?? null,
            'business' => $state['business'] ?? null,
            'paired_at' => $at($state['pairedAt'] ?? null),
            'last_connected_at' => $at($state['lastConnectedAt'] ?? null),
            'last_disconnect_code' => $state['lastDisconnectCode'] ?? null,
            'triage_state' => $state['triage']['state'] ?? null,
            'triage_expires_at' => $at($state['triage']['expiresAt'] ?? null),
        ], fn ($value) => $value !== null));
    }
}
