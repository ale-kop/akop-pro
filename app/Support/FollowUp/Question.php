<?php

namespace App\Support\FollowUp;

use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use App\Enums\InteractionType;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Support\Customers\Recommendation;
use Illuminate\Support\Str;

/**
 * One card on the home: a customer, why they came up, and the "Posso…?".
 *
 * Built fresh on every render and never stored — every field is either read
 * from the record or worded from it, and the one generated part (`opening`)
 * comes from the recommendation's own fingerprinted cache, which misses the
 * moment the customer's state moves.
 */
final readonly class Question
{
    /**
     * @param  array<int, string>  $lines  every reason, the primary one first
     * @param  array<int, array{action: FollowUpAction, label: string}>  $choices
     */
    public function __construct(
        public Customer $customer,
        public Reason $reason,
        public array $lines,
        public string $eyebrow,
        public string $title,
        public string $lead,
        public string $ask,
        public string $why,
        public array $choices,
        /** The customer's own last words, when the viewer may read them. */
        public ?Interaction $quote = null,
        /** What the recommendation already said, if it was asked. */
        public ?Recommendation $advice = null,
        /** @var array<int, ConversationHighlight> what stood out, one per kind */
        public array $highlights = [],
    ) {}

    public function firstName(): string
    {
        return Str::before(Str::squish($this->customer->name), ' ');
    }

    public function signal(): FollowUpSignal
    {
        return $this->reason->signal;
    }

    public function subjectId(): int
    {
        return $this->reason->subject->getKey();
    }

    /**
     * The first line to send, when a reading exists that says to send one on
     * WhatsApp — and only then. A recommendation for a call has nothing to
     * prefill in a chat.
     */
    public function opening(): ?string
    {
        return $this->advice?->verdict->actionable() && $this->advice->channel === InteractionType::WhatsApp
            ? $this->advice->opening
            : null;
    }

    /**
     * Whether the main answer opens the seller's WhatsApp.
     */
    public function opensWhatsapp(): bool
    {
        return $this->choices[0]['action'] === FollowUpAction::OpenWhatsapp;
    }

    /**
     * The wa.me link, carrying the opening when there is one. Null without a
     * number to point at, in which case the card offers to open the customer.
     */
    public function whatsappUrl(): ?string
    {
        return $this->opensWhatsapp() ? $this->customer->whatsappUrl($this->opening()) : null;
    }

    /**
     * Whether the card may offer to write the message: a WhatsApp answer with a
     * number to send it to, and no reading asked for yet. Once one was asked,
     * its answer stands — "sem base" included — until the record moves.
     */
    public function canSuggestMessage(): bool
    {
        return $this->whatsappUrl() !== null && $this->advice === null;
    }
}
