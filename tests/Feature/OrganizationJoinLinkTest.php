<?php

namespace Tests\Feature;

use App\Actions\Organizations\IssueJoinLink;
use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\AssertsWhatsAppLinks;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The organization's permanent join link.
 *
 * It is a **bearer credential** — no signature, no expiry, and it names an
 * organization rather than a person — so what is tested hardest here is not
 * that it works but what it is unable to do. Every one of those limits is what
 * makes a link that sits in a group chat forever an acceptable idea:
 *
 * - it creates a salesperson, never an administrator;
 * - it creates an account with no password, so holding the code never yields a
 *   session;
 * - rotation is instant for everybody holding the old one.
 *
 * The other half is the RLS door. Resolving a code happens with **no tenant**,
 * through a SECURITY DEFINER function, and a test that left a tenant set would
 * pass while every real visitor got a 404.
 */
class OrganizationJoinLinkTest extends TestCase
{
    use AssertsWhatsAppLinks, RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    // ------------------------------------------------------------ issuing it

    public function test_an_admin_issues_the_link_and_sees_it_on_the_team_screen(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->postJson(route('organization.join-link.store'))
            ->assertOk()
            ->assertJsonPath('title', 'Link da equipe');

        Tenancy::useId($admin->organization_id);
        $invite = OrganizationInvite::live()->firstOrFail();

        $this->assertSame($admin->id, $invite->created_by);
        $this->assertSame(OrganizationInvite::CODE_LENGTH, strlen($invite->code));

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee($invite->code);
    }

    /**
     * One live code at a time. Two would make revoking the first feel like it
     * did nothing.
     */
    public function test_issuing_again_retires_the_previous_link(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson(route('organization.join-link.store'))->assertOk();

        Tenancy::useId($admin->organization_id);
        $first = OrganizationInvite::live()->firstOrFail();

        $this->actingAs($admin)->postJson(route('organization.join-link.store'))->assertOk();

        Tenancy::useId($admin->organization_id);

        $this->assertNotNull($first->fresh()->revoked_at);
        $this->assertSame(1, OrganizationInvite::live()->count());

        // The retired row survives: "which link did this person come in
        // through" is asked after something has already gone wrong.
        $this->assertSame(2, OrganizationInvite::count());
    }

    public function test_a_salesperson_cannot_issue_or_revoke_a_link(): void
    {
        $organization = Organization::factory()->create();
        Tenancy::use($organization);

        $seller = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => UserRole::Salesperson->value,
        ]);

        $this->actingAs($seller)->postJson(route('organization.join-link.store'))->assertForbidden();
        $this->actingAs($seller)->deleteJson(route('organization.join-link.destroy'))->assertForbidden();
    }

    /**
     * The code is a credential, and a screen its reader cannot act on has no
     * business printing one.
     */
    public function test_the_code_is_not_rendered_for_somebody_who_cannot_manage_the_team(): void
    {
        [$organization, $invite] = $this->organizationWithLink();

        // A manager, not a salesperson: the whole organization screen is
        // management (`viewAny` on User), so a salesperson never reaches it and
        // would prove nothing here. A manager reads the screen and still may
        // not hand out a credential that adds people to the team.
        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => UserRole::Manager->value,
        ]);

        $this->actingAs($manager)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertDontSee($invite->code);
    }

    // ------------------------------------------------------------- joining

    /**
     * The page creates nothing. Every account is born from a handset, so its
     * one action is the WhatsApp link carrying `ENTRAR <code>` — joining
     * happens in that conversation (`WhatsappOnboardingTest`).
     */
    public function test_the_page_offers_only_the_whatsapp_link(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520999990000');

        [$organization, $invite] = $this->organizationWithLink();

        // No tenant and no session — exactly what a real visitor arrives with.
        Tenancy::forget();

        $page = $this->get(route('join.create', ['code' => $invite->code]))
            ->assertOk()
            ->assertSee($organization->name)
            ->assertSee('https://wa.me/5520999990000?text=ENTRAR%20'.$invite->code, false)
            ->assertDontSee('id="join-form"', false);

        $this->assertWhatsAppLinksOpenElsewhere($page->getContent());
    }

    /**
     * No route creates an account from an address: the URL answers GET and
     * nothing else, and the old "confira seu e-mail" screen is gone with the
     * form that led to it.
     */
    public function test_nothing_posted_to_the_link_creates_anybody(): void
    {
        [, $invite] = $this->organizationWithLink();
        Tenancy::forget();

        $this->postJson('/entrar/'.$invite->code, [
            'name' => 'Bruno Lima',
            'email' => 'bruno@empresa.example',
        ])->assertStatus(405);

        $this->get('/entrar/confira-seu-email')->assertNotFound();

        $this->assertNull(User::withoutGlobalScope('organization')->firstWhere('email', 'bruno@empresa.example'));
        $this->assertGuest();
    }

    public function test_a_revoked_link_stops_working_immediately(): void
    {
        [$organization, $invite] = $this->organizationWithLink();

        Tenancy::useId($organization->id);
        app(IssueJoinLink::class)->revoke($invite);
        Tenancy::forget();

        // The page explains rather than 404ing: a replaced link and a mistyped
        // one are different problems.
        $this->get(route('join.create', ['code' => $invite->code]))
            ->assertOk()
            ->assertSee('Convite indisponível')
            ->assertDontSee($organization->name);

    }

    /**
     * A code that never existed must not name an organization — otherwise
     * guessing at codes becomes a way to discover who uses AKOP Pro.
     */
    public function test_an_unknown_code_reveals_nothing(): void
    {
        $organization = Organization::factory()->create(['name' => 'Empresa Secreta']);
        Tenancy::forget();

        $this->get(route('join.create', ['code' => 'ZZZZZZZZZZZZ']))
            ->assertOk()
            ->assertSee('Convite indisponível')
            ->assertDontSee('Empresa Secreta');
    }

    public function test_a_malformed_code_never_reaches_the_database(): void
    {
        // Constrained at the router to the alphabet invites are minted from.
        $this->get('/entrar/short')->assertNotFound();
        $this->get('/entrar/lowercase123')->assertNotFound();
    }

    // ------------------------------------------------------------ the RLS door

    /**
     * The read that cannot happen under a policy, and the narrowest possible
     * answer to it.
     */
    public function test_the_code_resolves_to_an_organization_id_with_no_tenant(): void
    {
        [$organization, $invite] = $this->organizationWithLink();

        Tenancy::forget();

        // The table itself is invisible — that is the policy doing its job.
        $this->assertSame(0, OrganizationInvite::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('organization_invites')->count());

        // And the door returns an id, and nothing else.
        $this->assertSame($organization->id, OrganizationInvite::organizationIdFor($invite->code));
    }

    public function test_another_organizations_invite_is_unreachable_from_inside_a_tenant(): void
    {
        [, $invite] = $this->organizationWithLink();

        Tenancy::use(Organization::factory()->create());

        $this->assertNull(OrganizationInvite::withoutGlobalScopes()->find($invite->id));
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @return array{0: Organization, 1: OrganizationInvite}
     */
    private function organizationWithLink(): array
    {
        $admin = User::factory()->admin()->create();

        Tenancy::useId($admin->organization_id);

        $this->actingAs($admin);
        $invite = app(IssueJoinLink::class)->handle();

        app('auth')->forgetGuards();

        return [Tenancy::current(), $invite];
    }
}
