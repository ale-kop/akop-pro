<?php

namespace App\Support\Conversation;

use App\Actions\Deals\RecordDealFromConversation;
use App\Enums\DealValueSource;

/**
 * A negotiation a conversation appears to be about — read, not recorded.
 *
 * Everything here is a *proposal*, which is why it is a value object and not a
 * `Deal`: nothing has been written yet, and the decision of whether to open one
 * belongs to {@see RecordDealFromConversation}, which knows
 * what the customer already has.
 *
 * `valueCents` is null far more often than not, and null is the answer the
 * prompt is told to prefer. A price is asked for later; a wrong one is summed
 * into a pipeline report as money nobody sold — see {@see DealValueSource}.
 */
final readonly class ProposedDeal
{
    public function __construct(
        public string $title,
        public ?int $valueCents = null,
        public ?string $quote = null,
        public ?int $valueInteractionId = null,
    ) {}

    public function hasValue(): bool
    {
        return $this->valueCents !== null;
    }
}
