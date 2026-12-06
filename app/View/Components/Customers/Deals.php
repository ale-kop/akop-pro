<?php

namespace App\View\Components\Customers;

use App\Models\Customer;
use App\Models\Deal;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * A customer's deals — open ones first, then resolved, newest within each
 * group. Separate from `Customer.stage`: a deal being open/won/lost says
 * nothing about the coarser relationship state.
 */
class Deals extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-contexts-slot';

    public Collection $deals;

    public function __construct(public Customer $customer, ?Collection $deals = null)
    {
        $this->deals = $deals ?? static::query($customer);
    }

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    /**
     * The owner appears on every row, so the relation comes along — without it
     * this is an N+1 on any customer with more than one context.
     */
    public static function query(Customer $customer): Collection
    {
        return Deal::where('customer_id', $customer->getKey())
            ->with('user:id,name')
            ->orderByRaw("status = 'open' desc")
            ->orderByDesc('opened_at')
            ->get();
    }

    public function render()
    {
        return view('customers.partials.deals', ['slotId' => static::SLOT_ID]);
    }
}
