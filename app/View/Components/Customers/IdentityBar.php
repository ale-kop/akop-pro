<?php

namespace App\View\Components\Customers;

use App\Models\Customer;
use App\Support\Customers\OpenDeals;
use App\Support\WhatsApp\PhoneNumber;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * Who the panel is about, kept in its header once the name has scrolled away.
 *
 * The header says "Cliente" while the name is on screen; past it, the same
 * spot holds the photo and the name (`customer-identity.js` decides which).
 * Pressing the name drops the registration data under the header, read-only —
 * the place to change it is still the fact line at the top, and a second
 * editable copy would be a second answer to "what is this customer's e-mail".
 *
 * A slot because it repeats values edited elsewhere: the name, every fact and
 * the company. The responses that change them send it back, so what drops
 * down is never the value from before the edit.
 */
class IdentityBar extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-identity-bar-slot';

    public function __construct(public Customer $customer) {}

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    public function render()
    {
        $customer = $this->customer;
        $thread = $customer->isColleagueThread();

        return view('customers.partials.identity-bar', [
            'slotId' => static::SLOT_ID,
            'thread' => $thread,
            'facts' => $thread ? [] : $this->facts(),
            'openDeals' => $thread ? null : OpenDeals::for($customer)->label(),
            'whatsappUrl' => $thread ? null : $customer->whatsappUrl(),
        ]);
    }

    /**
     * Only what is filled: this copy cannot be edited, so an empty field here
     * would be a label with nothing to do about it.
     *
     * @return array<string, string>
     */
    private function facts(): array
    {
        $customer = $this->customer;

        return array_filter([
            'Cargo' => (string) $customer->job_title,
            'Empresa' => (string) $customer->company?->name,
            'WhatsApp' => PhoneNumber::display($customer->whatsapp_number),
            'Telefone' => PhoneNumber::display($customer->phone),
            'E-mail' => (string) $customer->email,
            'LinkedIn' => (string) $customer->linkedin_url,
            'Origem' => (string) $customer->source?->label(),
        ], 'filled');
    }
}
