<?php

namespace App\View\Components\Customers;

use App\Models\AgendaEntry;
use App\Models\Customer;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class Agenda extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-agenda-slot';

    public Collection $entries;

    public function __construct(public Customer $customer, ?Collection $entries = null)
    {
        $this->entries = $entries ?? static::query($customer);
    }

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    public static function query(Customer $customer): Collection
    {
        return AgendaEntry::where('customer_id', $customer->getKey())
            // Deliberately without `notADuplicate()`, unlike every aggregate
            // read-out. This is the one screen where somebody is looking at
            // this customer and can settle whether the scan was right, and a
            // flag nobody can see is the silent suppression the column exists
            // to replace.
            //
            // `withTrashed`, because the entry a flag points at is soft-deleted
            // in normal use — deleting is how somebody disagrees — and without
            // it the relation reads as null: the row lost its question on this
            // screen while the flag still kept it off the digest, so it looked
            // like a fresh suggestion that nothing else would ever mention.
            ->with(['duplicateOf' => fn ($query) => $query->withTrashed()->select('id', 'title', 'deleted_at')])
            // Whose words a quoted description carries (`descriptionFor()`).
            ->with('interaction:id,type,user_id')
            ->orderBy('done')
            ->orderByDesc('created_at')
            ->get();
    }

    public function render()
    {
        return view('customers.partials.agenda', ['slotId' => static::SLOT_ID]);
    }
}
