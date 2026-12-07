<?php

namespace Tests\Feature;

use App\Enums\SupportAction;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\SuperadminAuditLog;
use App\Models\User;
use App\Support\Superadmin\SupportSession;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * AKOP Pro support working inside a customer's organization.
 *
 * This is the one feature in the app that deliberately crosses the tenant
 * boundary a person is on, so nearly everything here is about the limits rather
 * than the capability: the password, the time-box, the revoked role, the
 * read/write split, the acts that stay forbidden throughout, and the record.
 *
 * **The agent stays themselves.** No test signs anybody in as a customer's
 * salesperson, because nothing in the feature does — what changes is the
 * organization the request is for, and `test_what_support_writes_carries_the_agents_own_identity`
 * is the assertion that keeps it that way.
 */
class SupportModeTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.superadmin_domains' => ['akop.pro']]);
    }

    // ------------------------------------------------------------------ entry

    public function test_entering_needs_the_agents_own_password(): void
    {
        $customer = $this->customerOrganization();

        $this->actingAs($this->superadmin());

        $this->post(route('superadmin.support.store', ['organizationId' => $customer->id]), [
            'password' => 'a-senha-errada',
        ])->assertSessionHasErrors('password');

        $this->assertFalse(SupportSession::isActive());
        $this->assertSame(0, SuperadminAuditLog::count());
    }

    public function test_entering_switches_the_tenant_without_switching_the_person(): void
    {
        $customer = $this->customerOrganization();
        $agent = $this->superadmin();

        $this->actingAs($agent);
        $this->enter($customer);

        $this->assertSame($customer->id, SupportSession::organizationId());

        // Still signed in as themselves — the whole point of choosing this over
        // impersonation.
        $this->assertSame($agent->id, auth()->id());
        $this->assertNotSame($customer->id, $agent->organization_id);
    }

    /**
     * The password is confirmed per entry and not per session, unlike Laravel's
     * `password.confirm`, whose three-hour window would let a second
     * organization be entered without asking again.
     */
    public function test_a_second_organization_asks_for_the_password_again(): void
    {
        $first = $this->customerOrganization();
        $second = $this->customerOrganization();

        $this->actingAs($this->superadmin());
        $this->enter($first);

        $this->post(route('superadmin.support.store', ['organizationId' => $second->id]))
            ->assertSessionHasErrors('password');

        $this->assertSame($first->id, SupportSession::organizationId());
    }

    // ----------------------------------------------------------- what it sees

    /**
     * Also the proof that the tenant actually moved: `customers.show` has no
     * `authorize()` call, so what resolves this record is route model binding
     * running under RLS. Without `SetCurrentOrganization` reading the visit,
     * the binding still runs in AKOP's own organization and answers 404.
     */
    public function test_support_reads_the_entered_organizations_records(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->actingAs($this->superadmin());
        $this->enter($customer);

        $this->get(route('customers.show', $record))->customerPanel()->assertOk()->assertSee('Marcos Silva');
    }

    /**
     * The mirror: a superadmin who has entered *nothing* has no more reach than
     * anybody else. There is no `Gate::before` in this app for exactly this
     * reason.
     *
     * What refuses here is the tenant, not a policy — `customers.show` has no
     * `authorize()` call, so route model binding under RLS is what produces the
     * 404. The policy layer is asserted separately below, because a test that
     * cannot tell the two apart would go on passing with the policy broken.
     */
    public function test_a_superadmin_who_has_entered_nothing_is_refused_by_the_tenant(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->actingAs($this->superadmin());

        $this->get(route('customers.show', $record))->assertNotFound();
    }

    /**
     * `User::actsFor()` on its own, asked in both directions with the tenant
     * already set — so the answer is the policy's and nothing else's.
     *
     * This is the assertion that says the reach comes from **the visit** and
     * never from the role. Reversed, `actsFor()` would be the `Gate::before`
     * this codebase deliberately refuses to write: every organization at once,
     * for anybody holding the flag.
     */
    public function test_the_policy_follows_the_visit_and_not_the_role(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');
        $agent = $this->superadmin();

        $this->actingAs($agent);

        Tenancy::useId($customer->id);
        $this->assertFalse(Gate::forUser($agent)->allows('update', $record));

        $this->enter($customer);

        Tenancy::useId($customer->id);
        $this->assertTrue(Gate::forUser($agent)->allows('update', $record));
    }

    /**
     * The navigation must not offer a link that cannot work.
     *
     * "Visão geral" is normally the signed-in person's own profile, and inside
     * a visit that page does not exist: route model binding for it runs under
     * the *entered* organization, where the agent's own row is filtered out by
     * the global scope. The link answered 404 — a dead end in the main menu,
     * with nothing to explain it.
     */
    public function test_the_overview_link_never_points_at_the_agents_own_profile_during_a_visit(): void
    {
        $customer = $this->customerOrganization();
        $agent = $this->superadmin();

        $this->actingAs($agent);
        $this->enter($customer);

        // The page it used to point at, from inside the visit.
        $this->get(route('profile.show', $agent))->assertNotFound();

        // Matched as a full href, not as a substring: `profile.show` renders
        // as `/1` and would be "found" inside `/1/edit` — which is a different
        // dead link, and one this test would then be quietly covering by
        // accident instead of on purpose. Both are asserted, separately.
        $page = $this->get(route('customers.index'))->assertOk();

        $page->assertDontSee('href="'.route('profile.show', $agent).'"', false);
        $page->assertDontSee('data-ak-modal-url="'.route('profile.edit', $agent).'"', false);
    }

    // --------------------------------------------------------- read vs. write

    public function test_a_visit_starts_read_only(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->actingAs($this->superadmin());
        $this->enter($customer);

        $this->patch(route('customers.update', $record), ['name' => 'Marcos Editado'])
            ->assertForbidden();

        Tenancy::useId($customer->id);
        $this->assertSame('Marcos Silva', $record->fresh()->name);
    }

    public function test_writing_works_once_it_is_unlocked(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->actingAs($this->superadmin());
        $this->enter($customer);

        $this->post(route('superadmin.support.writes'))->assertRedirect();

        $this->patch(route('customers.update', $record), ['name' => 'Marcos Editado'])
            ->assertOk();

        Tenancy::useId($customer->id);
        $this->assertSame('Marcos Editado', $record->fresh()->name);
    }

    /**
     * **The reason (b) was chosen over impersonation.** A record touched during
     * support must not read as though the customer's own salesperson touched
     * it — that would forge their history.
     */
    public function test_what_support_writes_carries_the_agents_own_identity(): void
    {
        $customer = $this->customerOrganization();
        $agent = $this->superadmin();

        $this->actingAs($agent);
        $this->enter($customer);
        $this->post(route('superadmin.support.writes'));

        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->post(route('customers.agenda.store', $record), ['kind' => 'task', 'title' => 'Retornar ligação'])
            ->assertOk();

        Tenancy::useId($customer->id);

        $task = AgendaEntry::sole();

        $this->assertSame($customer->id, $task->organization_id);
        $this->assertSame($agent->id, $task->created_by);
    }

    // ---------------------------------------------------- what stays forbidden

    /**
     * Each of these does something a support agent has no business doing on
     * somebody's behalf, and each is irreversible or identity-shaped. Refused
     * with writes *already unlocked*, which is the case that matters.
     *
     * `profile.password.update` is the sharpest: the project's oldest invariant
     * is that nobody but the account holder ever sets a password, and support
     * mode is precisely the back door that rule exists to keep shut.
     */
    public function test_some_acts_are_refused_even_with_writing_unlocked(): void
    {
        $customer = $this->customerOrganization();

        $this->actingAs($this->superadmin());
        $this->enter($customer);
        $this->post(route('superadmin.support.writes'));

        Tenancy::useId($customer->id);
        $member = User::factory()->create(['organization_id' => $customer->id]);

        $this->post(route('whatsapp.signup.session'))->assertForbidden();
        $this->patch(route('profile.password.update', $member))->assertForbidden();
        $this->delete(route('organization.members.destroy', $member))->assertForbidden();
        $this->post(route('profile.password.link', $member))->assertForbidden();
        // Linking a seller's WhatsApp to the direct connection, or removing it, is theirs
        // alone. The policy refuses the agent too, so the sentence is what
        // shows it was the visit's guard that answered, not the policy.
        $guard = 'Esta ação não pode ser feita a partir do modo de suporte.';
        $this->postJson(route('profile.linked-device.store', $member), ['risk_acknowledged' => '1'])
            ->assertForbidden()->assertJsonPath('message', $guard);
        $this->deleteJson(route('profile.linked-device.destroy', $member))
            ->assertForbidden()->assertJsonPath('message', $guard);

        Tenancy::useId($customer->id);
        $this->assertModelExists($member->fresh());
    }

    /**
     * Leaving must never be one of the things a read-only visit refuses, or the
     * agent is trapped inside it.
     */
    public function test_leaving_always_works_even_while_read_only(): void
    {
        $customer = $this->customerOrganization();

        $this->actingAs($this->superadmin());
        $this->enter($customer);

        $this->delete(route('superadmin.support.destroy'))->assertRedirect(route('superadmin.index'));

        $this->assertFalse(SupportSession::isActive());
    }

    /**
     * Signing out is the other way to leave, and it is recorded as leaving:
     * the visit's last line is otherwise whatever was looked at before it.
     */
    public function test_signing_out_works_while_read_only_and_ends_the_visit_on_record(): void
    {
        $customer = $this->customerOrganization();

        $this->actingAs($this->superadmin());
        $this->enter($customer);

        $this->delete(route('login.destroy'))->assertRedirect(route('login.create'));

        $this->assertGuest();
        $this->assertFalse(SupportSession::isActive());

        $last = SuperadminAuditLog::latest('id')->first();
        $this->assertSame(SupportAction::Exit, $last->action);
        $this->assertSame($customer->id, $last->organization_id);
        $this->assertSame(0, SuperadminAuditLog::where('action', SupportAction::Refused)->count());
    }

    // -------------------------------------------------------------- the fuses

    /**
     * A fixed time-box that activity does not extend: a visit is a visit, and
     * one that could be kept open by working in it is not time-boxed at all.
     */
    public function test_the_visit_expires_on_its_own(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->actingAs($this->superadmin());
        $this->enter($customer);

        $this->travel(SupportSession::MINUTES + 1)->minutes();

        $this->get(route('customers.show', $record))->assertNotFound();
        $this->assertFalse(SupportSession::isActive());
    }

    /**
     * Re-checked on every request rather than trusted from the door: revoking
     * the role ends any visit in flight, without anybody having to find the
     * session and destroy it.
     */
    public function test_revoking_the_role_ends_a_visit_already_in_progress(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');
        $agent = $this->superadmin();

        // A real session login and not `actingAs()`: `actingAs` only sets the
        // guard's user in memory, so `forgetGuards()` below would leave the
        // test signed out entirely and every assertion after it would pass for
        // the wrong reason — a redirect to /login, not a 404. Signing in
        // properly is what makes the guard re-read the row from the database
        // and actually see the revocation.
        $this->post(route('login.store'), ['email' => $agent->email, 'password' => 'password'])->assertOk();

        $this->enter($customer);

        $this->artisan('akop:superadmin', ['email' => $agent->email, '--revoke' => true, '--force' => true]);
        $this->app['auth']->forgetGuards();

        $this->get(route('customers.show', $record))->assertNotFound();
        $this->assertFalse(SupportSession::isActive());
    }

    // --------------------------------------------------------------- the record

    public function test_every_step_of_a_visit_is_recorded(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');
        $agent = $this->superadmin();

        $this->actingAs($agent);
        $this->enter($customer);
        $this->post(route('superadmin.support.writes'));
        $this->patch(route('customers.update', $record), ['name' => 'Marcos Editado']);
        $this->delete(route('superadmin.support.destroy'));

        $actions = SuperadminAuditLog::orderBy('id')->pluck('action')->map->value->all();

        // Four names for four different acts, and exactly one `request`: the
        // support controls write their own line and are excluded from the
        // generic one, so `request` rows are always somebody touching the
        // customer's data and never bookkeeping.
        $this->assertSame(['enter', 'allow_writes', 'request', 'exit'], $actions);

        $entry = SuperadminAuditLog::orderBy('id')->first();

        // The ids join while both rows exist; the text is what survives either
        // of them being deleted.
        $this->assertSame($agent->id, $entry->user_id);
        $this->assertSame($agent->email, $entry->actor_email);
        $this->assertSame($customer->id, $entry->organization_id);
        $this->assertSame($customer->name, $entry->organization_name);
    }

    /**
     * **Keys, never values.** The log sits outside RLS and is read by AKOP
     * staff, so recording values would copy a customer's data — and, on the
     * wrong route, a password — out of the tenant that owns it into a table
     * nothing filters.
     */
    public function test_the_record_keeps_the_shape_of_a_change_and_not_its_content(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->actingAs($this->superadmin());
        $this->enter($customer);
        $this->post(route('superadmin.support.writes'));
        $this->patch(route('customers.update', $record), ['name' => 'Marcos Editado']);

        $line = SuperadminAuditLog::where('action', SupportAction::Request)->latest('id')->first();

        $this->assertSame(['name'], $line->payload_keys);
        $this->assertSame(200, $line->status);
        $this->assertStringNotContainsString('Marcos Editado', json_encode($line->toArray()));
    }

    /**
     * A refusal is the more interesting half of an audit trail.
     */
    public function test_a_refused_attempt_is_recorded_too(): void
    {
        $customer = $this->customerOrganization();
        $record = $this->customerNamed($customer, 'Marcos Silva');

        $this->actingAs($this->superadmin());
        $this->enter($customer);

        $this->patch(route('customers.update', $record), ['name' => 'Marcos Editado'])->assertForbidden();

        $line = SuperadminAuditLog::where('action', SupportAction::Refused)->sole();

        $this->assertSame(403, $line->status);
        $this->assertSame('customers.update', $line->route_name);
    }

    /**
     * The log is AKOP Pro's record, not the tenant's — so it must stay readable
     * from outside any organization, and from inside a different one.
     */
    public function test_the_record_is_not_filtered_by_whoever_reads_it(): void
    {
        $first = $this->customerOrganization();

        $this->actingAs($this->superadmin());
        $this->enter($first);
        $this->delete(route('superadmin.support.destroy'));

        Tenancy::forget();
        $this->assertSame(2, SuperadminAuditLog::count());

        Tenancy::useId($this->customerOrganization()->id);
        $this->assertSame(2, SuperadminAuditLog::count());
    }

    // ---------------------------------------------------------------- fixtures

    private function enter(Organization $organization): void
    {
        $this->post(route('superadmin.support.store', ['organizationId' => $organization->id]), [
            'password' => 'password',
        ])->assertRedirect();
    }

    private function customerOrganization(): Organization
    {
        $organization = Organization::factory()->create();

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

    private function superadmin(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'suporte@akop.pro',
            'password' => 'password',
        ]);

        $user->forceFill(['is_superadmin' => true])->save();

        Tenancy::forget();

        return $user;
    }
}
