<?php

namespace App\View\Components\Customers;

use App\Models\Customer;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * The line of registration data under the customer's name.
 *
 * A slot only because of the company: every other value here is an
 * `x-forms.inline-edit`, which redraws itself from the save it made, while the
 * company is decided in a modal that closes over a line it has to leave
 * correct. Redrawing the whole line is what keeps that from being a second
 * place where the company's name is written — one that would go on showing the
 * old one whenever anybody renames a company somewhere else.
 */
class FactLine extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-fact-line-slot';

    public function __construct(public Customer $customer) {}

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    public function render()
    {
        return view('customers.partials.fact-line', ['slotId' => static::SLOT_ID]);
    }
}
