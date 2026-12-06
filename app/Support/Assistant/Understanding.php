<?php

namespace App\Support\Assistant;

use App\Enums\AssistantIntent;

/**
 * What one inbound message was understood to be.
 *
 * Five fields rather than the two this used to be an array of, because writing
 * needs three things reading never did: the words to write, which word the
 * salesperson reached for, and — the one that decides whether anything is asked
 * before committing — whether a model was involved at all.
 *
 * `payload` and `hint` are the only things here the model may contribute beyond
 * the name, and neither is ever used to *find* anything. A payload is stored
 * verbatim or parsed by PHP into a typed value; a hint is read through
 * `tryFrom` against a fixed vocabulary and falls back to a default. The rule the
 * whole channel rests on is unchanged: the model never names the record, so
 * classification still cannot leak what lookup cannot reach.
 */
final class Understanding
{
    public function __construct(
        public readonly AssistantIntent $intent,
        /** The customer as the salesperson wrote it — a search string, nothing more. */
        public readonly ?string $customerName = null,
        /** What to write. Null when the intent writes nothing; '' when they typed a command word and stopped. */
        public readonly ?string $payload = null,
        /** The command word that matched, or the kind the model read. Never an identifier. */
        public readonly ?string $hint = null,
        /**
         * True when `Shortcuts` answered and the model was never asked.
         *
         * It is what lets a write commit without a confirmation: nothing
         * interpreted the message, so there is nothing to have misread.
         */
        public readonly bool $deterministic = false,
    ) {}

    /**
     * The same reading, no longer trusted to act on its own.
     *
     * What a spoken message becomes. The grammar is a *deliberate* act — nobody
     * types a colon by speaking — so a transcript that happens to match it
     * matched by accident, and "liguei pro João às 3:30" would otherwise split
     * into a customer and a note that were never meant as either.
     *
     * Only writes are downgraded at the call site; a spoken read keeps the fast
     * path, because a misheard "tel do João" costs one more question and a
     * misheard write costs a record.
     */
    public function spoken(): self
    {
        return new self($this->intent, $this->customerName, $this->payload, $this->hint, deterministic: false);
    }

    /**
     * The same reading with the intent filled in from the carried subject.
     *
     * "Manda do João também" names somebody and says nothing about what to
     * send, so the classifier lands on `ajuda` — correctly, in isolation. The
     * missing half comes from the previous reply, in PHP.
     */
    public function withIntent(AssistantIntent $intent): self
    {
        return new self($intent, $this->customerName, $this->payload, $this->hint, $this->deterministic);
    }
}
