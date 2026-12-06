<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\SuperadminAuditLog;
use App\Models\User;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Reading AKOP Pro's support record.
 *
 * The log itself is covered by `SupportModeTest` — what is written, and what is
 * deliberately not. This is about it being *readable*: grouped into visits
 * rather than shown as a wall of independent events, filterable to one
 * organization, and still refusing to show a customer's data to the people
 * reading it.
 */
class SupportAuditScreenTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.superadmin_domains' => ['akop.pro']]);
    }

    public function test_it_shows_a_visit_with_who_where_and_what_changed(): void
    {
        $customer = $this->customerOrganization('Valdez Comercial');
        $agent = $this->superadmin();

        $this->actingAs($agent);
        $this->visit($customer, changing: true);

        $this->get(route('superadmin.audit'))
            ->assertOk()
            ->assertSee($agent->email)
            ->assertSee('Valdez Comercial')
            ->assertSee('Edição liberada')
            ->assertSee('1 alteração')
            // The field that was submitted, never what it was set to.
            ->assertSee('campos: name');
    }

    /**
     * **The reason `visit_id` exists.** Two agents inside the same organization
     * produce interleaved rows, and a log that inferred visit boundaries from
     * the actor and the clock would attribute one person's changes to the
     * other exactly when somebody is trying to find out who did something.
     */
    public function test_two_visits_to_one_organization_stay_apart(): void
    {
        $customer = $this->customerOrganization('Valdez Comercial');

        $first = $this->superadmin('ana@akop.pro');
        $this->actingAs($first);
        $this->visit($customer, changing: true);

        $second = $this->superadmin('bruno@akop.pro');

        // A session carries the hash of the credential that opened it, and
        // `AuthenticateWebSession` drops it when that stops matching — which is
        // exactly what handing one person's session to another looks like. Two
        // agents in one test means two sessions, or the second one is a guest
        // and every assertion after it passes for the wrong reason.
        $this->flushSession();
        $this->actingAs($second);
        $this->visit($customer, changing: false);

        $visits = SuperadminAuditLog::query()->distinct()->count('visit_id');
        $this->assertSame(2, $visits);

        $page = $this->get(route('superadmin.audit'))->assertOk();

        $page->assertSee('ana@akop.pro');
        $page->assertSee('bruno@akop.pro');

        // One of them changed something and the other only looked, and the
        // screen has to be able to say which.
        $page->assertSee('1 alteração');
        $page->assertSee('Somente leitura');
    }

    /**
     * Entering a second organization without leaving the first is allowed — it
     * re-confirms the password on its own — so it has to start a **new** visit.
     * Carrying the id across would produce one visit block whose organization
     * changes halfway down, which is not a thing that happened.
     */
    public function test_moving_straight_to_another_organization_starts_a_new_visit(): void
    {
        $valdez = $this->customerOrganization('Valdez Comercial');
        $padaria = $this->customerOrganization('Padaria do Zé');

        $this->actingAs($this->superadmin());

        foreach ([$valdez, $padaria] as $organization) {
            $this->post(route('superadmin.support.store', ['organizationId' => $organization->id]), [
                'password' => 'password',
            ])->assertRedirect();
        }

        $byVisit = SuperadminAuditLog::all()->groupBy('visit_id');

        $this->assertCount(2, $byVisit);

        // And each visit names exactly one organization.
        $byVisit->each(fn ($events) => $this->assertCount(1, $events->pluck('organization_id')->unique()));
    }

    public function test_it_filters_to_one_organization(): void
    {
        $valdez = $this->customerOrganization('Valdez Comercial');
        $padaria = $this->customerOrganization('Padaria do Zé');

        $this->actingAs($this->superadmin());
        $this->visit($valdez);
        $this->visit($padaria);

        $this->get(route('superadmin.audit', ['organizacao' => $valdez->id]))
            ->assertOk()
            ->assertSee('Valdez Comercial')
            ->assertDontSee('Padaria do Zé');
    }

    /**
     * A visit nobody left is not missing data — it means the time-box ended it,
     * which is worth seeing: closing the tab leaves a live session behind on a
     * shared machine.
     */
    public function test_a_visit_nobody_left_says_so(): void
    {
        $customer = $this->customerOrganization('Valdez Comercial');

        $this->actingAs($this->superadmin());

        $this->post(route('superadmin.support.store', ['organizationId' => $customer->id]), [
            'password' => 'password',
        ])->assertRedirect();

        $this->get(route('superadmin.audit'))
            ->assertOk()
            ->assertSee('Encerrada pelo prazo');
    }

    /**
     * The screen is behind the same door as the rest of the console — 404, not
     * 403, for everybody else.
     */
    public function test_an_ordinary_user_cannot_read_the_record(): void
    {
        $this->actingAs(User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'vendedor@empresa.example',
        ]));

        $this->get(route('superadmin.audit'))->assertNotFound();
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * A complete visit: enter, optionally unlock and change something, leave.
     */
    private function visit(Organization $organization, bool $changing = false): void
    {
        $this->post(route('superadmin.support.store', ['organizationId' => $organization->id]), [
            'password' => 'password',
        ])->assertRedirect();

        if ($changing) {
            $this->post(route('superadmin.support.writes'));

            $record = $this->customerNamed($organization, 'Marcos Silva');

            $this->patch(route('customers.update', $record), ['name' => 'Marcos Editado'])->assertOk();
        }

        $this->delete(route('superadmin.support.destroy'))->assertRedirect();
    }

    private function customerOrganization(string $name): Organization
    {
        $organization = Organization::factory()->create(['name' => $name]);

        Tenancy::forget();

        return $organization;
    }

    private function customerNamed(Organization $organization, string $name): Customer
    {
        Tenancy::useId($organization->id);

        $owner = User::factory()->create(['organization_id' => $organization->id]);

        $customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $organization->id,
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
            'name' => $name,
        ]);

        Tenancy::forget();

        return $customer;
    }

    private function superadmin(string $email = 'suporte@akop.pro'): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => $email,
            'password' => 'password',
        ]);

        $user->forceFill(['is_superadmin' => true])->save();

        Tenancy::forget();

        return $user;
    }
}
