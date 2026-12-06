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
 * The writers `/empresas` spent its first months without.
 *
 * `customers.company_id` was a column nothing set: the screen over it rendered,
 * its tests passed against hand-built fixtures, and no real organization ever
 * matched a row. This class is the other half — creating, editing, deleting,
 * and the one that actually fills the column, which is picking a company on the
 * customer's own screen.
 *
 * The attach tests are the important ones, and what they pin moved once: the
 * customer screen used to take the company as typed text, where a slip of the
 * finger created a second row for a company already present — invisibly, since
 * both rows read correctly on their own page while that company's customers are
 * split between them. It is a picker now, so creating is an act of its own; the
 * resolution stayed, because the offer to create is made against a list drawn a
 * moment earlier and only the write can settle whether the name is still free.
 */
class CompanyCrudTest extends TestCase
{
    use RefreshesTenantDatabase;

    // ------------------------------------------------------------------ create

    public function test_it_creates_a_company_from_the_list(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $response = $this->postJson(route('companies.store'), ['name' => 'Acme Serviços'])
            ->assertOk()
            ->assertJsonPath('message', 'Empresa criada.');

        // The redrawn list, not just a 200: the whole point of the slot is that
        // the new row appears without a reload, and a response that returns an
        // empty one passes every other assertion here.
        $this->assertStringContainsString('Acme Serviços', $response->json('updatableSlots.0.content'));

        $this->assertDatabaseHas('companies', [
            'organization_id' => $user->organization_id,
            'name' => 'Acme Serviços',
        ]);
    }

    public function test_it_refuses_a_second_company_with_the_same_name_however_it_was_typed(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $this->company($user, 'Construtora Aracê');

        // Folded on both sides — accents and case are not what makes two
        // companies different, and a duplicate here is what would later make
        // the attach-by-name resolution ambiguous.
        $this->postJson(route('companies.store'), ['name' => 'construtora arace'])
            ->assertStatus(422)
            // The app's own renderer flattens a ValidationException into the
            // toast shape (`message`/`title`/`type`), so there is no `errors`
            // bag to assert against — see `bootstrap/app.php`.
            ->assertJsonPath('message', 'Já existe uma empresa com esse nome.');

        $this->assertSame(1, Company::count());
    }

    /**
     * Another organization's company is not a duplicate of ours, and the
     * uniqueness check must not leak its existence by refusing the name.
     */
    public function test_the_duplicate_check_stops_at_the_organization(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->company($stranger, 'Acme Serviços');

        $this->actingAs($this->member());

        $this->postJson(route('companies.store'), ['name' => 'Acme Serviços'])->assertOk();
    }

    public function test_it_refuses_a_company_with_no_name(): void
    {
        $this->actingAs($this->member());

        $this->postJson(route('companies.store'), ['name' => '  '])
            ->assertStatus(422);

        $this->assertSame(0, Company::count());
    }

    // ------------------------------------------------------------------ update

    public function test_it_renames_a_company_from_its_own_page(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');

        $this->patchJson(route('companies.update', $company), ['name' => 'Acme Logística'])
            ->assertOk()
            ->assertJsonPath('inlineValue', 'Acme Logística');

        $this->assertSame('Acme Logística', $company->refresh()->name);
    }

    /**
     * Saving a company's own name back on to itself is not a duplicate of
     * itself — without the `whereKeyNot`, every second edit of an unchanged
     * field reports one.
     */
    public function test_a_company_may_keep_its_own_name(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');

        $this->patchJson(route('companies.update', $company), ['name' => 'Acme Serviços'])->assertOk();
    }

    /**
     * Stored in the punctuated shape whatever was typed, the same argument
     * `PhoneNumber::normalize()` makes: two spellings of one registration make
     * the column useless as a key and the duplicate check blind.
     */
    public function test_it_stores_a_cnpj_in_one_shape_however_it_was_typed(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');

        $this->patchJson(route('companies.update', $company), ['cnpj' => '12345678000190'])
            ->assertOk()
            // The field on screen has to be told, or it goes on showing the
            // digits that were typed until the next reload.
            ->assertJsonPath('inlineValue', '12.345.678/0001-90');

        $this->assertSame('12.345.678/0001-90', $company->refresh()->cnpj);
    }

    /**
     * Receita Federal's alphanumeric CNPJ began being issued in 2026: letters
     * are legal in the first twelve positions. A `ctype_digit` rule would pass
     * every test written against an old registration and refuse the first new
     * one somebody typed.
     */
    public function test_it_accepts_an_alphanumeric_cnpj(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');

        $this->patchJson(route('companies.update', $company), ['cnpj' => '12ABC34501DE35'])
            ->assertOk();

        $this->assertSame('12.ABC.345/01DE-35', $company->refresh()->cnpj);
    }

    /**
     * The CNPJ field is masked, and with the alphanumeric shape: mask.js's
     * `cnpj` takes a letter in the first twelve positions, as `Cnpj` does. A
     * digits-only mask would strip the letters out of a new registration
     * before it ever reached the rule above.
     */
    public function test_the_cnpj_field_carries_its_mask(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');

        $this->get(route('companies.show', $company))
            ->assertOk()
            ->assertSee('data-ak-mask="cnpj"', false);
    }

    public function test_it_refuses_a_cnpj_that_is_not_whole(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');

        $this->patchJson(route('companies.update', $company), ['cnpj' => '12.345'])
            ->assertStatus(422);

        $this->assertNull($company->refresh()->cnpj);
    }

    public function test_a_cnpj_may_be_cleared(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços', ['cnpj' => '12.345.678/0001-90']);

        $this->patchJson(route('companies.update', $company), ['cnpj' => ''])->assertOk();

        $this->assertNull($company->refresh()->cnpj);
    }

    public function test_it_refuses_a_cnpj_another_company_already_has(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $this->company($user, 'Acme Serviços', ['cnpj' => '12.345.678/0001-90']);
        $other = $this->company($user, 'Zeta Log');

        // Typed unpunctuated, so this also pins that the duplicate check runs
        // against the normalized value rather than the raw submission.
        $this->patchJson(route('companies.update', $other), ['cnpj' => '12345678000190'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Já existe uma empresa com esse CNPJ.');

        $this->assertNull($other->refresh()->cnpj);
    }

    // ------------------------------------------------------------------ delete

    /**
     * The customers are deliberately left pointing at the deleted row: the
     * SoftDeletes scope is what makes `$customer->company` read as null, and
     * that costs no second write while keeping the attachments recoverable.
     */
    public function test_deleting_a_company_leaves_its_customers_alone(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');
        $customer = $this->customer($user, 'Marcos Silva', $company);

        $this->deleteJson(route('companies.destroy', $company))
            ->assertOk()
            ->assertJsonPath('redirect', route('companies.index'));

        $this->assertSoftDeleted($company);
        $this->assertSame($company->getKey(), $customer->refresh()->company_id);
        $this->assertNull($customer->fresh()->company);
    }

    // ------------------------------------------------------------------ attach

    public function test_the_picker_lists_the_organizations_companies(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $this->company($user, 'Acme Serviços');
        $customer = $this->customer($user, 'Marcos Silva');

        $content = $this->getJson(route('customers.company.edit', $customer))
            ->assertOk()
            ->json('content');

        $this->assertStringContainsString('Acme Serviços', $content);
        $this->assertStringContainsString(route('customers.company.options', $customer), $content);
    }

    /**
     * The search is what replaces typing the name into the record, so it has to
     * fold the way the rest of the app does — somebody mid-call does not reach
     * for the accented key.
     */
    public function test_the_search_finds_a_company_however_it_was_typed(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $this->company($user, 'Construtora Aracê');
        $this->company($user, 'Zeta Log');
        $customer = $this->customer($user, 'Marcos Silva');

        $options = $this->getJson(route('customers.company.options', [$customer, 'search' => 'arace']))
            ->assertOk()
            ->json('updatableSlots.0.content');

        $this->assertStringContainsString('Construtora Aracê', $options);
        $this->assertStringNotContainsString('Zeta Log', $options);
    }

    /**
     * The whole point of the picker: creating is an act of its own, offered
     * under the list and never something a typo does on the way past.
     */
    public function test_the_search_offers_to_create_only_what_does_not_exist(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $this->company($user, 'Construtora Aracê');
        $customer = $this->customer($user, 'Marcos Silva');

        // An exact name, however it was accented or cased, is not a company to
        // create — it is the row already on the screen.
        $this->assertStringNotContainsString(
            'e vincular',
            $this->getJson(route('customers.company.options', [$customer, 'search' => 'construtora arace']))
                ->json('updatableSlots.0.content'),
        );

        // A name that merely *matches* one is still a different company:
        // "Construtora" is not "Construtora Aracê".
        $partial = $this->getJson(route('customers.company.options', [$customer, 'search' => 'Construtora']))
            ->json('updatableSlots.0.content');

        $this->assertStringContainsString('Construtora Aracê', $partial);
        $this->assertStringContainsString('e vincular', $partial);

        // And an empty box offers nothing: there is no name to create.
        $this->assertStringNotContainsString(
            'e vincular',
            $this->getJson(route('customers.company.options', $customer))->json('updatableSlots.0.content'),
        );
    }

    public function test_picking_a_company_attaches_the_customer_to_it(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');
        $customer = $this->customer($user, 'Marcos Silva');

        $response = $this->putJson(route('customers.company.update', [$customer, $company]))
            ->assertOk()
            ->assertJsonPath('message', 'Cliente vinculado a Acme Serviços.')
            // The modal closes over the value it just changed, so the line
            // under the name is redrawn with it — that is what the slot is for.
            ->assertJsonPath('modalIdToClose', 'main-modal');

        $this->assertSame($company->getKey(), $customer->refresh()->company_id);
        $this->assertStringContainsString('Acme Serviços', $response->json('updatableSlots.0.content'));
    }

    public function test_creating_from_the_picker_creates_the_company_and_says_so(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $customer = $this->customer($user, 'Marcos Silva');

        $this->postJson(route('customers.company.store', $customer), ['name' => 'Acme Serviços'])
            ->assertOk()
            // Creating a row is not something to do silently behind a search
            // box — the message is what tells the person it happened.
            ->assertJsonPath('message', 'Empresa "Acme Serviços" criada e vinculada.');

        $this->assertSame('Acme Serviços', $customer->refresh()->company->name);
    }

    /**
     * The one failure this whole design has to avoid. Two rows for one company
     * splits its customers between them and reads correctly on both pages.
     *
     * The picker only offers to create a name nothing matched, so this is the
     * request that arrives after somebody else took it — a colleague, another
     * tab, the assistant — between the list being drawn and the row being
     * clicked. The answer is the row that exists, and the message says so
     * rather than claiming a creation that did not happen.
     */
    public function test_creating_a_name_that_already_exists_attaches_instead_of_duplicating(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Construtora Aracê');
        $customer = $this->customer($user, 'Marcos Silva');

        $this->postJson(route('customers.company.store', $customer), ['name' => 'construtora arace'])
            ->assertOk()
            ->assertJsonPath('message', 'Cliente vinculado a Construtora Aracê.');

        $this->assertSame(1, Company::count());
        $this->assertSame($company->getKey(), $customer->refresh()->company_id);
    }

    public function test_it_refuses_to_create_a_company_with_no_name_from_the_picker(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $customer = $this->customer($user, 'Marcos Silva');

        $this->postJson(route('customers.company.store', $customer), ['name' => '  '])
            ->assertStatus(422);

        $this->assertSame(0, Company::count());
    }

    public function test_removing_the_company_detaches_without_deleting_it(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $company = $this->company($user, 'Acme Serviços');
        $customer = $this->customer($user, 'Marcos Silva', $company);

        $this->deleteJson(route('customers.company.destroy', $customer))
            ->assertOk()
            ->assertJsonPath('message', 'Cliente desvinculado da empresa.');

        $this->assertNull($customer->refresh()->company_id);
        $this->assertModelExists($company);
    }

    /**
     * `company` is not a column, and `Customer` must never gain it in
     * `$fillable` — a mass-assignable name would be a way to set `company_id`
     * that skips the picker and the resolution alike.
     */
    public function test_the_company_name_never_reaches_mass_assignment(): void
    {
        $this->assertNotContains('company', (new Customer)->getFillable());
    }

    /**
     * And the field it replaced is gone for good: a customer endpoint that
     * still took a company name would be the typo-creates-a-company path this
     * screen exists to close, left open behind the picker.
     */
    public function test_the_customer_endpoint_no_longer_takes_a_company_name(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $customer = $this->customer($user, 'Marcos Silva');

        $this->patchJson(route('customers.update', $customer), ['company' => 'Acme Serviços'])->assertOk();

        $this->assertNull($customer->refresh()->company_id);
        $this->assertSame(0, Company::count());
    }

    public function test_it_never_attaches_a_company_from_another_organization(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirs = $this->company($stranger, 'Acme Serviços');

        $user = $this->member();
        $this->actingAs($user);
        $customer = $this->customer($user, 'Marcos Silva');

        // Not listed, so it cannot be picked...
        $this->assertStringNotContainsString(
            'Acme Serviços',
            $this->getJson(route('customers.company.options', [$customer, 'search' => 'Acme']))
                ->json('updatableSlots.0.content'),
        );

        // ...and not reachable by its id either: binding runs under the global
        // scope and the policy, so a stranger's company is a 404.
        $this->putJson(route('customers.company.update', [$customer, $theirs]))->assertNotFound();

        // A name typed in full creates a company of *ours* rather than finding
        // theirs — the resolution reads under the tenant like everything else.
        $this->postJson(route('customers.company.store', $customer), ['name' => 'Acme Serviços'])->assertOk();

        $attached = $customer->refresh()->company;

        $this->assertNotSame($theirs->getKey(), $attached->getKey());
        $this->assertSame($user->organization_id, $attached->organization_id);
    }

    // ------------------------------------------------------------------- guards

    public function test_a_visitor_writes_nothing(): void
    {
        $user = $this->member();
        $company = $this->company($user, 'Acme Serviços');

        $customer = $this->customer($user, 'Marcos Silva');

        $this->postJson(route('companies.store'), ['name' => 'Nova'])->assertUnauthorized();
        $this->patchJson(route('companies.update', $company), ['name' => 'Outra'])->assertUnauthorized();
        $this->deleteJson(route('companies.destroy', $company))->assertUnauthorized();

        // The picker is four more verbs on the same data, and the modal's own
        // content is the door to them — a read that answered a visitor would
        // hand out the organization's customer list a company at a time.
        $this->getJson(route('customers.company.edit', $customer))->assertUnauthorized();
        $this->getJson(route('customers.company.options', $customer))->assertUnauthorized();
        $this->postJson(route('customers.company.store', $customer), ['name' => 'Nova'])->assertUnauthorized();
        $this->putJson(route('customers.company.update', [$customer, $company]))->assertUnauthorized();
        $this->deleteJson(route('customers.company.destroy', $customer))->assertUnauthorized();

        $this->assertSame('Acme Serviços', $company->refresh()->name);
        $this->assertNull($customer->refresh()->company_id);
    }

    public function test_another_organization_cannot_write_to_a_company(): void
    {
        $owner = $this->member();
        $company = $this->company($owner, 'Acme Serviços');

        $this->actingAs($this->member());

        $this->patchJson(route('companies.update', $company), ['name' => 'Sequestrada'])->assertNotFound();
        $this->deleteJson(route('companies.destroy', $company))->assertNotFound();

        // Read from inside the owner's tenant on purpose. `refresh()` would
        // run as the organization now acting and find nothing, which is the
        // same green whether or not the row survived — and
        // `withoutGlobalScopes()` is not enough either: it drops the Eloquent
        // scope and the RLS policy still filters. Entering the tenant is the
        // only way to see the row the assertion is about.
        $untouched = Tenancy::runFor(
            $owner->organization_id,
            fn () => Company::withTrashed()->findOrFail($company->getKey()),
        );

        $this->assertSame('Acme Serviços', $untouched->name);
        $this->assertNull($untouched->deleted_at);
    }

    private function member(): User
    {
        return User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);
    }

    private function company(User $owner, string $name, array $attributes = []): Company
    {
        return Company::withoutGlobalScopes()->create(array_merge([
            'organization_id' => $owner->organization_id,
            'name' => $name,
        ], $attributes));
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
