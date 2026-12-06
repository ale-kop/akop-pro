<?php

namespace App\View\Components\Customers;

use App\Models\Customer;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * The two buttons beside the customer's name: their WhatsApp chat and the
 * panel's own link.
 *
 * They sat in the panel's header, where on a phone they took the width the
 * name needs once it moves up there. The chat opens the salesperson's own app
 * and sends nothing ({@see Customer::whatsappUrl()}).
 *
 * A slot because the chat link is built from `whatsapp_number`, which is edited
 * inline right under it: without the redraw, a corrected number would go on
 * opening the old chat until a reload.
 */
class ContactActions extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-contact-actions-slot';

    public function __construct(public Customer $customer) {}

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    public function render()
    {
        return view('customers.partials.contact-actions', [
            'slotId' => static::SLOT_ID,
            // A colleague is not somebody being sold to, and their thread is
            // already the conversation.
            'whatsappUrl' => $this->customer->isColleagueThread() ? null : $this->customer->whatsappUrl(),
        ]);
    }
}
