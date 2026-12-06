<?php

namespace App\View\Components\Companies;

use App\Models\Company;
use App\Models\Customer;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * Who belongs to this company, on the company's own page.
 *
 * A slot because the list is what changes when somebody is attached elsewhere
 * and the page is reopened — and because the company's header edits post from
 * the same screen, where a stale count under a renamed heading would be the
 * only thing on the page still saying the old truth.
 */
class Customers extends Component
{
    use Renderable;

    public const SLOT_ID = 'company-customers-slot';

    public Collection $customers;

    public function __construct(public Company $company, ?Collection $customers = null)
    {
        $this->customers = $customers ?? static::query($company);
    }

    public static function slot(Company $company): array
    {
        return (new static($company))->toSlot();
    }

    /**
     * Constrained to what the row draws, with the avatar relation and the last
     * interaction eager loaded — a list is exactly where a lazy one costs a
     * query per customer.
     */
    public static function query(Company $company): Collection
    {
        return Customer::query()
            ->where('company_id', $company->getKey())
            ->with('latestInteraction')
            ->withAvatar()
            ->orderBy('name')
            ->get();
    }

    public function render()
    {
        return view('companies.partials.customers', ['slotId' => static::SLOT_ID]);
    }
}
