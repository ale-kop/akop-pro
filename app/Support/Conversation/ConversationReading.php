<?php

namespace App\Support\Conversation;

use App\Enums\AgendaEntryKind;
use App\Enums\HighlightKind;
use Illuminate\Support\Carbon;

/**
 * Everything one pass over a settled conversation concluded.
 *
 * Five questions, one model call, because they are all about the same fifteen
 * messages: what the salesperson owes, what the customer promised, what is
 * being negotiated, what stood out, and what both sides scheduled. Asking them separately would read the conversation three
 * times and pay for it three times, with three watermarks able to drift apart.
 *
 * An object rather than an array with string keys because the two halves are
 * consumed by different writers — the agenda entries by
 * `RecordPendingRequests` and the deal by `RecordDealFromConversation` — and a
 * misspelled key would read as "nothing found", which is also what a correct
 * empty answer looks like.
 */
final readonly class ConversationReading
{
    /**
     * @param  array<int, array{kind: AgendaEntryKind, title: string, description: ?string, quote: ?string, interaction_id: ?int, said_on: ?Carbon, deadline: ?string, duplicate_of: ?int}>  $entries
     * @param  array<int, array{kind: HighlightKind, text: string, quote: string, interaction_id: int, said_on: Carbon, deadline: ?string}>  $highlights
     * @param  array<int, array{id: int, interaction_id: int}>  $resolved  highlights a later message says no longer hold, and that message
     * @param  array<int, array{title: string, when: string, when_said_on: Carbon, quote: string, interaction_id: int, said_on: Carbon, duplicate_of: ?int}>  $appointments  visits and meetings both sides agreed to
     * @param  array<int, array{id: int, when: string, when_said_on: Carbon, interaction_id: int, said_on: Carbon}>  $rescheduled  events a later message moves
     * @param  array<int, array{id: int, interaction_id: int, said_on: Carbon}>  $cancelled  events a later message calls off
     */
    public function __construct(
        public array $entries = [],
        public ?ProposedDeal $deal = null,
        public array $highlights = [],
        public array $resolved = [],
        public array $appointments = [],
        public array $rescheduled = [],
        public array $cancelled = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->entries === [] && $this->deal === null && $this->highlights === [] && $this->resolved === []
            && $this->appointments === [] && $this->rescheduled === [] && $this->cancelled === [];
    }
}
