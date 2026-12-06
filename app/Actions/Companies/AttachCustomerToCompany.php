<?php

namespace App\Actions\Companies;

use App\Models\Company;
use App\Models\Customer;
use App\Support\Search\Unaccented;

/**
 * "This customer belongs to that company" — the one writer of `company_id`.
 *
 * There are two ways in, and the split is the whole design. {@see handle()}
 * takes a row that already exists, which is what the picker on the customer
 * screen sends: a company is *chosen*, never spelled, so a typo can no longer
 * invent an organization nobody meant to create. {@see byName()} is the other
 * half — somebody typed a name the list did not have — and it is the only path
 * that may create.
 *
 * What `byName()` costs is a resolution step with exactly one job: **never
 * create a second row for a company that is already here**. So the lookup is
 * folded on both sides (`Unaccented`, the same comparison the search box and
 * `ResolveCustomer` use): "Construtora Aracê", "construtora arace" and
 * "CONSTRUTORA ARACE" all find the existing row. That matters even behind a
 * picker, which only offers to create a name nothing matched: the list somebody
 * is looking at is a snapshot, and a colleague, another tab or the assistant can
 * take that name between the list being drawn and the row being clicked. The
 * write is the only moment able to settle it, and this is what makes it settle
 * on one row rather than two.
 *
 * Both entry points return the company (`null` for detached), and
 * `wasRecentlyCreated` on it is what tells the caller whether a row was made —
 * Eloquent's own flag rather than a result type of ours, so it cannot fall out
 * of step with what actually happened in the database.
 */
class AttachCustomerToCompany
{
    /**
     * Attach to a company that exists, or detach when handed `null`.
     *
     * Clearing deliberately leaves the company standing: it has its own page,
     * its own CNPJ and probably other customers, and "this person no longer
     * works there" is not a reason to delete an organization.
     */
    public function handle(Customer $customer, ?Company $company): ?Company
    {
        $customer->update(['company_id' => $company?->getKey()]);

        return $company;
    }

    /**
     * The typed name — find it however it was accented or cased, create it only
     * when nothing matches, and attach either way.
     */
    public function byName(Customer $customer, string $name): Company
    {
        $name = trim($name);

        $company = Unaccented::equals(Company::query(), 'name', $name)->first()
            ?? Company::create(['name' => $name]);

        return $this->handle($customer, $company);
    }
}
