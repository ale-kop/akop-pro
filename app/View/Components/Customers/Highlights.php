<?php

namespace App\View\Components\Customers;

use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * "Destaques" on the customer page — what stood out in the conversations:
 * "Atenção", "Decisão", "A favor", "Prazo", "O que quer", "Alçada /
 * restrição". Only what is still current
 * ({@see ConversationHighlight::scopeCurrent()}), the newest few of each kind
 * ({@see ConversationHighlight::newestPerKind()}), newest first by when it was
 * said, each pointing at the message it came from.
 *
 * It replaces the "Objeções" list the conversation read used to show: those
 * carried no date and no message, and were carried forward forever.
 */
class Highlights extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-highlights-slot';

    /** @var Collection<int, ConversationHighlight> */
    public Collection $highlights;

    public function __construct(public Customer $customer, ?Collection $highlights = null)
    {
        $this->highlights = $highlights ?? static::query($customer);
    }

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    /**
     * @return Collection<int, ConversationHighlight>
     */
    public static function query(Customer $customer): Collection
    {
        return ConversationHighlight::newestPerKind($customer->conversationHighlights()
            ->current()
            ->with('interaction')
            ->get());
    }

    public function render()
    {
        return view('customers.partials.highlights', ['slotId' => static::SLOT_ID]);
    }
}
