<?php

namespace App\Actions\WhatsApp;

use App\Models\WhatsappSignupSession;

/**
 * Records one event from the Embedded Signup popup.
 *
 * Meta puts the fields sometimes in `data`, sometimes at the event's root, and
 * the set changes with the type — CANCEL carries `current_step`, ERROR carries
 * the message, FINISH carries the assets. Reading from both places avoids losing
 * a field when the shape changes, and the raw payload is stored whole anyway.
 */
class RecordSignupSession
{
    /** Stamped with whoever had the popup open: the session's user. */
    public function handle(array $payload): WhatsappSignupSession
    {
        $field = fn (string $key) => $this->field($payload, $key);

        return WhatsappSignupSession::create([
            'user_id' => auth()->id(),
            'session_id' => $field('session_id'),
            'event' => $this->eventOf($payload),
            'current_step' => $field('current_step'),
            'waba_id' => $field('waba_id'),
            'phone_number_id' => $field('phone_number_id'),
            'business_id' => $field('business_id'),
            'error_code' => $field('error_code'),
            'error_message' => $field('error_message'),
            'payload' => $payload,
        ]);
    }

    /**
     * Backstop for the popup's channel 2: if the fire-and-forget session record
     * failed, the completion still leaves the artifact App Review asks for.
     * Without a session_id there is no reliable key to collapse distinct
     * attempts.
     */
    public function handleOnce(array $payload): ?WhatsappSignupSession
    {
        $sessionId = $this->field($payload, 'session_id');

        if ($sessionId && WhatsappSignupSession::where('session_id', $sessionId)
            ->where('event', $this->eventOf($payload))
            ->exists()
        ) {
            return null;
        }

        return $this->handle($payload);
    }

    /**
     * Meta puts the same field sometimes in `data`, sometimes at the event's
     * root, and the place changes with the type. Reading from both avoids losing
     * a field when the shape changes.
     */
    private function field(array $payload, string $key): mixed
    {
        return $payload['data'][$key] ?? $payload[$key] ?? null;
    }

    /**
     * The event `handleOnce()` looks up has to be exactly the one `handle()`
     * records. If the two drift apart, the `exists()` never matches and the
     * backstop goes back to duplicating every completion — with no error
     * anywhere.
     *
     * A nameless event should not happen, but discarding the row would lose
     * precisely the odd case worth investigating.
     */
    private function eventOf(array $payload): string
    {
        return $this->field($payload, 'event') ?? 'UNKNOWN';
    }
}
