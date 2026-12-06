<?php

namespace App\Http\Controllers;

use App\Actions\Companies\AttachCustomerToCompany;
use App\Http\Requests\Companies\StoreCompanyRequest;
use App\Http\Requests\Companies\UpdateCompanyRequest;
use App\Models\Company;
use App\Models\Customer;
use App\View\Components\Companies;
use Illuminate\Http\Request;

/**
 * The organization's companies — who the customers belong to.
 *
 * **This screen was read-only for most of its life, and the note that used to
 * stand here is worth keeping in summary**: nothing in the application wrote a
 * `Company` or set `customers.company_id`, the only rows came from
 * `AnalystDemoSeeder`, and the empty state said so in those words rather than
 * "nenhum resultado" — which would have read as a search that matched nothing.
 * A screen over a column no writer produces is the failure this repo has
 * already shipped once, where the tests passed against fixtures and production
 * never matched a row.
 *
 * That is fixed rather than papered over: creating happens here, and attaching
 * happens on the customer, in a picker that searches this same list and can
 * create from it — {@see CustomerCompanyController}.
 * The two halves are separate on purpose: a company created here with no
 * customer is a real thing somebody is about to sell to, and an attach that had
 * to visit this screen first is the friction that left the column empty.
 *
 * Isolation is the ordinary two layers — `BelongsToOrganization`'s global scope
 * and the `tenant_isolation` policy on `companies` — so a company from another
 * tenant is not found by route binding and is a 404 before reaching here.
 */
class CompanyController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Company::class);

        $search = (string) $request->input('filter.search', '');

        if ($request->wantsJson()) {
            return response()->json([
                'updatableSlots' => [Companies\Index::slot($search)],
            ]);
        }

        return view('companies.index', [
            'companies' => Companies\Index::query($search),
            'filterSearch' => $search,
        ]);
    }

    public function show(Company $company)
    {
        $this->authorize('view', $company);

        return view('companies.show', [
            'company' => $company,
            'customers' => Companies\Customers::query($company),
        ]);
    }

    /**
     * The filter is carried through so that creating a company while a search
     * is applied redraws the list still filtered — the same thing the customer
     * list does on a save from its panel. Without it the list silently widens
     * under somebody who had narrowed it.
     */
    public function store(StoreCompanyRequest $request)
    {
        $this->authorize('create', Company::class);

        Company::create($request->validated());

        return response()->json([
            'message' => 'Empresa criada.',
            'updatableSlots' => [
                Companies\Index::slot((string) $request->input('filter.search', '')),
            ],
        ]);
    }

    public function update(UpdateCompanyRequest $request, Company $company)
    {
        $this->authorize('update', $company);

        $data = $request->validated();
        $company->update($data);

        // One inline edit is one field, so the first key is the field — and
        // `null` when a request carries nothing this action accepts.
        $field = array_key_first($data);

        return response()->json([
            'message' => 'Alterações salvas.',
            // What actually got stored, which is not what was typed whenever a
            // CNPJ arrives unpunctuated: "12345678000190" comes back
            // "12.345.678/0001-90". Without this the field goes on showing the
            // typed spelling until a reload.
            'inlineValue' => $field ? (string) $company->{$field} : null,
        ]);
    }

    /**
     * Removing one customer from this company, from the company's own page.
     *
     * The same Action the customer screen attaches with, handed `null` —
     * detaching is one of the outcomes it already owns, and a second
     * `update(['company_id' => null])` written here is the copy that drifts.
     *
     * `scopeBindings()` on the route resolves the customer *through* the
     * company, so a customer who does not belong to it is a 404 rather than a
     * detach that silently did nothing.
     */
    public function detach(Company $company, Customer $customer, AttachCustomerToCompany $attach)
    {
        $this->authorize('update', $company);
        $this->authorize('update', $customer);

        $attach->handle($customer, null);

        return response()->json([
            'message' => $customer->name.' não pertence mais a esta empresa.',
            'updatableSlots' => [Companies\Customers::slot($company)],
        ]);
    }

    /**
     * Soft-deleted, and the customers are deliberately left pointing at it.
     *
     * `Company` uses SoftDeletes, so its own global scope is what makes
     * `$customer->company` read as null everywhere — the screens are correct
     * the moment this runs, with no second write over the customer table. What
     * that buys is that restoring the row restores the attachments with it,
     * which clearing `company_id` here would have thrown away permanently in
     * exchange for nothing visible.
     */
    public function destroy(Company $company)
    {
        $this->authorize('delete', $company);

        $company->delete();

        return response()->json([
            'message' => 'Empresa apagada.',
            'redirect' => route('companies.index'),
        ]);
    }
}
