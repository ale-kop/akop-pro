<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Reported — never thrown — when the direct-connection sidecar's trail carries an
 * event that needs a person: a 1:1 message that left the pipeline with no
 * state (`reconciliation_mismatch`), a stanza the send allowlist refused
 * (`guard_refused`), or a session the decryption breaker stopped
 * (`breaker_open` — it stays stopped until `direct:resume`). Ids and counts
 * only; the trail has nothing else.
 */
class LinkedDeviceAlarm extends RuntimeException
{
    public const TYPES = ['reconciliation_mismatch', 'guard_refused', 'breaker_open'];

    // `canary_missed` is raised by Laravel itself (LinkedDeviceCanary), not
    // read from the sidecar's trail, so it is not among the TYPES above.

    public static function from(int $deviceId, string $type, array $data): self
    {
        return new self("direct-connection device {$deviceId}: {$type} ".json_encode($data));
    }
}
