<?php

namespace App\Actions\Assistant\Commands;

/**
 * A read that ends by asking which one.
 *
 * The sibling of {@see OffersAWrite}, and deliberately a second interface rather
 * than a second method on it: a draft awaiting *yes* and a list awaiting *a
 * number* are answered by different checks in `HandleAssistantCommand`, and a
 * command implementing one must not be able to satisfy the other by accident.
 *
 * What comes back is the raw offer array — the same shape `askWhichOne()`
 * builds, stored on the outbound message and read back by
 * `AssistantMessage::pendingOffer()`. It is not a `Draft`: a draft is a write
 * already read into fields, and this is a question with nothing decided yet.
 */
interface OffersAChoice
{
    /**
     * The numbered list this command's last answer left open, if it left one.
     *
     * Read straight after `handle()` on the same instance, which is what the
     * container hands out per resolution.
     *
     * @return array<string, mixed>|null
     */
    public function offered(): ?array;
}
