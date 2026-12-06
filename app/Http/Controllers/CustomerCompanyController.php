<?php

namespace App\Http\Controllers;

use App\Actions\Companies\AttachCustomerToCompany;
use App\Http\Requests\StoreCustomerCompanyRequest;
use App\Models\Company;
use App\Models\Customer;
use App\View\Components\Customers\CompanyOptions;
use App\View\Components\Customers\FactLine;
use App\View\Components\Customers\IdentityBar;
use Illuminate\Http\Request;

/**
 * Which company a customer belongs to — the picker behind the "Empresa" value
 * in the fact line.
 *
 * It is four verbs on one thing rather than a field on `CustomerController`,
 * because `company` is the one fact on that screen that is not a column: every
 * other one is a string this customer owns, and this one is a row shared with
 * everybody else who works there. The picker is what makes that visible —
 * searching finds companies that exist, and creating one is a separate act with
 * its own verb, its own route and its own sentence back.
 *
 * Every write ends the same way: the fact line is redrawn and the modal is
 * closed. The line is a slot for exactly this reason — the company's name is
 * rendered from the relation, so it is right after an attach with nothing to
 * keep in sync.
 */
class CustomerCompanyController extends Controller
{
    /**
     * `#main-modal`'s content.
     *
     * Authorized as the write it leads to rather than as a read: there is
     * nothing on this screen somebody may look at but not do.
     */
    public function edit(Customer $customer)
    {
        $this->authorize('sell', $customer);

        return response()->json([
            'content' => view('customers.partials.company-picker', [
                'customer' => $customer->loadMissing('company'),
            ])->render(),
        ]);
    }

    /**
     * The list, redrawn for what has been typed.
     *
     * A slot rather than a `content` like the modal above, so the search
     * replaces the options and leaves the search box — and the caret in it —
     * exactly where they are.
     */
    public function options(Request $request, Customer $customer)
    {
        $this->authorize('sell', $customer);

        return response()->json([
            'updatableSlots' => [
                CompanyOptions::slot($customer, (string) $request->input('search', '')),
            ],
        ]);
    }

    /**
     * The typed name, which is the only thing here that may create a row.
     *
     * Announced as a creation rather than as "Alterações salvas.": a screen
     * that makes companies quietly is one whose duplicates nobody notices. The
     * Action decides which of the two sentences is true — see why it can still
     * answer "vinculado" to a request that asked to create.
     */
    public function store(StoreCustomerCompanyRequest $request, Customer $customer, AttachCustomerToCompany $attach)
    {
        $this->authorize('sell', $customer);
        $this->authorize('create', Company::class);

        $company = $attach->byName($customer, $request->validated('name'));

        return $this->saved($customer, $company->wasRecentlyCreated
            ? 'Empresa "'.$company->name.'" criada e vinculada.'
            : 'Cliente vinculado a '.$company->name.'.');
    }

    /**
     * Attaching to a company that already exists — a row picked from the list.
     *
     * No `scopeBindings()`: the company is not nested under the customer, it is
     * a sibling of it. What keeps another organization's company out is the
     * ordinary pair — the global scope and the `tenant_isolation` policy — so a
     * stranger's id is a 404 at binding, before the policy below is consulted.
     */
    public function update(Customer $customer, Company $company, AttachCustomerToCompany $attach)
    {
        $this->authorize('sell', $customer);
        $this->authorize('view', $company);

        $attach->handle($customer, $company);

        return $this->saved($customer, 'Cliente vinculado a '.$company->name.'.');
    }

    /**
     * "This person no longer works there", which is not a reason to delete the
     * company — see the Action.
     */
    public function destroy(Customer $customer, AttachCustomerToCompany $attach)
    {
        $this->authorize('sell', $customer);

        $attach->handle($customer, null);

        return $this->saved($customer, 'Cliente desvinculado da empresa.');
    }

    /**
     * `load()` and not `loadMissing()`: the relation was read on the way in and
     * is now one attach out of date, so a missing-only load is what would leave
     * the redrawn line showing the company the customer had a moment ago.
     */
    private function saved(Customer $customer, string $message)
    {
        return response()->json([
            'message' => $message,
            'updatableSlots' => [
                FactLine::slot($customer->load('company')),
                IdentityBar::slot($customer),
            ],
            'modalIdToClose' => 'main-modal',
        ]);
    }
}
