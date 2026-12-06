<?php

namespace App\View\Components\Customers;

use App\Models\ConversationShare;
use App\Models\Customer;
use App\Services\Customers\ConversationSharing;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * The signed-in owner's live links for this customer, and the one just
 * issued.
 *
 * `$issuedUrl` exists in exactly one response — the one that created it. Only
 * the token's hash is stored, so there is no way to show it again, and the
 * list below says so by listing links without their address.
 */
class ConversationShareLinks extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-conversation-share-links-slot';

    /** @var Collection<int, ConversationShare> */
    public Collection $links;

    public function __construct(
        public Customer $customer,
        public ?string $issuedUrl = null,
        ?Collection $links = null,
    ) {
        $viewer = auth()->user();

        $this->links = $links ?? ($viewer ? app(ConversationSharing::class)->liveLinks($viewer, $customer) : new Collection);
    }

    public static function slot(Customer $customer, ?string $issuedUrl = null): array
    {
        return (new static($customer, $issuedUrl))->toSlot();
    }

    public function render()
    {
        return view('customers.partials.conversation-share-links', ['slotId' => static::SLOT_ID]);
    }
}
