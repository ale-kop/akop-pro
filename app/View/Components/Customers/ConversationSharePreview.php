<?php

namespace App\View\Components\Customers;

use App\Models\Customer;
use App\Models\Interaction;
use App\Services\Customers\ConversationSharing;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * What a link from the chosen period would hold, shown to its owner before it
 * exists. Each row carries the hash of its words as drawn here, and issuing
 * keeps only the rows that still match it — so the preview is a promise about
 * the link, not an approximation of it.
 */
class ConversationSharePreview extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-conversation-share-preview-slot';

    /**
     * @param  Collection<int, Interaction>|null  $rows  null until a period was asked for
     */
    public function __construct(public Customer $customer, public ?Collection $rows = null) {}

    /**
     * @param  Collection<int, Interaction>|null  $rows
     */
    public static function slot(Customer $customer, ?Collection $rows = null): array
    {
        return (new static($customer, $rows))->toSlot();
    }

    public function fingerprint(Interaction $interaction): string
    {
        return ConversationSharing::fingerprint($interaction);
    }

    public function render()
    {
        return view('customers.partials.conversation-share-preview', ['slotId' => static::SLOT_ID]);
    }
}
