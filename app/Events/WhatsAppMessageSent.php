<?php

namespace App\Events;

/**
 * Meta accepted an outbound message. Fired by the two send actions and by
 * nothing else.
 *
 * It exists so the meter can be a listener here too, for the same two reasons
 * it is one on the AI side: a send action that called the meter directly would
 * have to care whether the meter is working, and a new send path added later
 * would be counted only if somebody remembered to count it. Firing at the
 * bottom of `SendWhatsAppMessage::handle()` and `SendWhatsAppTemplate::handle()`
 * — the two places a request actually leaves for Meta — makes that
 * remembering unnecessary.
 *
 * **Only what Meta accepted.** A failed send throws before this point and is
 * not billed, so it must not be recorded: an over-count of failures reads as
 * spend that never happened.
 *
 * What it does *not* carry is which feature it belongs to. That travels
 * through `Measured::as()`, exactly as it does for an AI call, so there is one
 * mechanism to understand rather than two.
 */
class WhatsAppMessageSent
{
    public function __construct(
        /** Meta's own `wamid…`, when it answered with one — the idempotency key. */
        public readonly ?string $messageId,
        /** The number it left through; AKOP Pro's own, or the organization's. */
        public readonly ?string $phoneNumberId,
    ) {}
}
