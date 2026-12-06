<?php

namespace App\Actions\LinkedDevice;

use App\Exceptions\LinkedDeviceAlarm;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;

/**
 * The canary, free: AKOP Pro's assistant already writes to sellers — the
 * morning agenda, most days — through the official API, so every notice that
 * goes out to a seller whose number the direct connection reads is a message that device
 * must receive. Armed when the notice leaves, answered when the device hears
 * the assistant's number, checked by `direct:drain`.
 *
 * What it proves: the session is connected, a 1:1 message from an
 * established sender arrives, decrypts and is handled. What it does not: a
 * first contact, LID addressing, the write path — those are the breaker's,
 * the reconciliation's and the tests'. A day with nothing on the agenda sends
 * no notice, and so tests nothing; that day is not an alarm.
 */
class LinkedDeviceCanary
{
    public const DEADLINE_MINUTES = 15;

    /**
     * A notice just left for this seller. Inside the seller's organization
     * whatever the caller stands in: some notices go out with no tenant at
     * all, and the device table is under RLS.
     */
    public function arm(User $seller): void
    {
        Tenancy::runFor($seller->organization_id, fn () => WhatsappLinkedDevice::live()
            ->where('user_id', $seller->id)
            ->where('status', 'connected')
            ->update(['canary_sent_at' => now()]));
    }

    /** The device received something from the assistant's number. */
    public function seen(WhatsappLinkedDevice $device): void
    {
        $device->update(['canary_seen_at' => now()]);
    }

    /**
     * Past the deadline with nothing heard: reported once, and the
     * expectation cleared so the next notice arms it again.
     */
    public function check(WhatsappLinkedDevice $device): void
    {
        $sent = $device->canary_sent_at;
        if (! $sent || $sent->greaterThan(now()->subMinutes(self::DEADLINE_MINUTES))) {
            return;
        }

        if (! $device->canary_seen_at || $device->canary_seen_at->lessThan($sent)) {
            report(LinkedDeviceAlarm::from($device->id, 'canary_missed', ['sent_at' => $sent->toIso8601String()]));
        }

        $device->update(['canary_sent_at' => null]);
    }
}
