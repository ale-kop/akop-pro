<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `/empresas` — reading the organization's companies.
 *
 * **This suite used to open by warning that it proved a screen over a dead
 * column**: nothing in the application created a `Company` or set
 * `customers.company_id`, so every populated test here built its rows by hand
 * and matched nothing in production. That is no longer true — `CompanyCrudTest`
 * covers the writers, and the first test below now asserts the empty state of
 * an organization that *can* create one.
 *
 * The rows are still built by hand here, and that stays deliberate: this class
 * is about what the screens render, and a test that had to drive the create
 * form first would fail for two reasons at once.
 */
class CompanyScreenTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * The wording is the assertion, not the emptiness.
     *
     * "Nenhum resultado" would read as a search that matched nothing, which is
     * a different fact and sends the reader to check their filter. An empty
     * list here means nobody has added one, and the sentence says what to do
     * about it — which is only honest because the form is on the same screen.
     */
    public function test_an_organization_with_no_companies_is_told_what_to_do(): void
    {
        $this->actingAs($this->member());

        $this->get(route('companies.index'))
            ->assertOk()
            ->assertSee('Nenhuma empresa ainda')
            ->assertSee('Crie a primeira')
            // The form itself, not just the sentence pointing at it.
            ->assertSee(route('companies.store'), escape: false);
    }

    public function test_it_lists_the_companies_with_how_many_customers_each_has(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $acme = $this->company($user, 'Acme Serviços');
        $this->customer($user, 'Marcos Silva', $acme);
        $this->customer($user, 'Joana Prado', $acme);
        $this->company($user, 'Zeta Log');

        $this->get(route('companies.index'))
            ->assertOk()
            ->assertSee('Acme Serviços')
            ->assertSee('2 clientes')
            ->assertSee('Zeta Log')
            // Singular is not "1 clientes". The list is read at a glance and
            // that is the kind of thing a reader notices before the number.
            ->assertSee('0 clientes')
            ->assertSeeInOrder(['Acme Serviços', 'Zeta Log']);
    }

    /**
     * Accents are not part of the question: somebody typing "Servicos" means
     * "Serviços". Same `Unaccented` idiom the customer list uses.
     */
    public function test_the_search_ignores_accents_and_says_so_when_nothing_matches(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $this->company($user, 'Acme Serviços');
        $this->company($user, 'Zeta Log');

        $this->get(route('companies.index', ['filter' => ['search' => 'servicos']]))
            ->assertOk()
            ->assertSee('Acme Serviços')
            ->assertDontSee('Zeta Log');

        // A filter that matched nothing is the reader's own doing, and must not
        // borrow the "nothing writes companies yet" explanation.
        $this->get(route('companies.index', ['filter' => ['search' => 'nada disso']]))
            ->assertOk()
            ->assertSee('Nenhuma empresa com esse nome')
            ->assertDontSee('Crie a primeira');
    }

    public function test_the_company_page_lists_only_its_own_customers(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $acme = $this->company($user, 'Acme Serviços');
        $this->customer($user, 'Marcos Silva', $acme);
        $this->customer($user, 'Fora da Acme', $this->company($user, 'Zeta Log'));
        $this->customer($user, 'Sem empresa');

        $this->get(route('companies.show', $acme))
            ->assertOk()
            ->assertSee('Marcos Silva')
            ->assertDontSee('Fora da Acme')
            ->assertDontSee('Sem empresa');
    }

    /**
     * The two layers, and the one that does not depend on the other: route
     * binding runs under the global scope *and* the `tenant_isolation` policy,
     * so another organization's company is a 404 rather than a 403.
     */
    public function test_a_company_from_another_organization_is_not_reachable(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirs = $this->company($stranger, 'De outra organização');

        $this->actingAs($this->member());

        $this->get(route('companies.show', $theirs))->assertNotFound();
    }

    /**
     * The policy on its own, because the screen cannot show it working.
     *
     * Route binding runs under the global scope and RLS, so the cross-org
     * request above is a 404 whether or not `CompanyController::show()`
     * authorizes at all — remove the `authorize()` call and that test stays
     * green. This is the assertion that fails instead, and it is the reason the
     * call is there: it keeps a route that takes an id straight from the URL
     * from depending on a tenant set several layers away.
     */
    public function test_the_policy_refuses_another_organization_without_relying_on_the_scope(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirs = $this->company($stranger, 'De outra organização');

        $mine = $this->member();

        // Fetched from inside its own tenant, because `withoutGlobalScopes()`
        // turns off the Eloquent scope and nothing else — the RLS policy still
        // filters, and the read comes back empty. That is the point of the two
        // layers, and it is also why this test has to enter the tenant to get
        // hold of the row the policy is then asked about.
        $unscoped = Tenancy::runFor(
            $stranger->organization_id,
            fn () => Company::findOrFail($theirs->getKey()),
        );

        $this->assertFalse($mine->can('view', $unscoped));
        $this->assertTrue($stranger->can('view', $unscoped));
    }

    public function test_a_visitor_is_sent_to_the_login_form(): void
    {
        $this->get(route('companies.index'))->assertRedirect(route('login.create'));
    }

    public function test_the_navigation_points_at_the_real_screen(): void
    {
        $this->actingAs($this->member());

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertSee(route('companies.index'), escape: false);
    }

    private function member(): User
    {
        return User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);
    }

    private function company(User $owner, string $name): Company
    {
        return Company::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'name' => $name,
        ]);
    }

    private function customer(User $owner, string $name, ?Company $company = null): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'company_id' => $company?->getKey(),
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => $name,
        ]);
    }
}
