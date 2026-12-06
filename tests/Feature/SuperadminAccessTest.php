<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Who gets into AKOP Pro's support console, and how that is granted.
 *
 * The whole point of this phase is the door, so the tests are mostly about who
 * is refused. Two conditions have to hold together — the flag and the e-mail
 * domain — and each is asserted on its own, because a check that reads only one
 * of them passes every test written against the other.
 */
class SuperadminAccessTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.superadmin_domains' => ['akop.pro']]);
    }

    public function test_a_superadmin_reaches_the_console(): void
    {
        $this->actingAs($this->superadmin());

        $this->get('/superadmin')->assertOk()->assertSee('Suporte AKOP Pro');
    }

    /**
     * 404 and not 403: a 403 confirms the area exists to anybody who types the
     * path.
     */
    public function test_an_ordinary_user_is_told_there_is_nothing_there(): void
    {
        $this->actingAs($this->user());

        $this->get('/superadmin')->assertNotFound();
    }

    /**
     * The flag is the identity, so an `@akop.pro` address on its own is
     * somebody who happens to work here, not somebody who was granted access.
     */
    public function test_the_email_domain_alone_grants_nothing(): void
    {
        $this->actingAs($this->user(['email' => 'suporte@akop.pro']));

        $this->get('/superadmin')->assertNotFound();
    }

    /**
     * And the mirror: the flag alone is not enough either. This is what makes a
     * flag left behind on somebody who has left — and taken their address with
     * them — stop working on its own.
     */
    public function test_the_flag_alone_grants_nothing(): void
    {
        $this->actingAs($this->superadmin(['email' => 'ex-funcionario@example.com']));

        $this->get('/superadmin')->assertNotFound();
    }

    public function test_no_configured_domain_means_nobody_at_all(): void
    {
        config(['akop.superadmin_domains' => []]);

        $this->actingAs($this->superadmin());

        $this->get('/superadmin')->assertNotFound();
    }

    /**
     * A guest gets the same 404 as everybody else, and that is why the group
     * carries `EnsureSuperadmin` *instead of* `auth`: a redirect to the login
     * page is itself an answer — it says there is something here worth signing
     * in for. Adding `auth` back, in either order, turns this red: `Authenticate`
     * sits in the framework's middleware priority list and is sorted ahead of
     * ours whatever the route file says.
     */
    public function test_a_guest_is_not_redirected_to_the_login_page(): void
    {
        $this->get('/superadmin')->assertNotFound();
    }

    // ------------------------------------------------------------- the grant

    public function test_the_command_grants_and_revokes_the_role(): void
    {
        $user = $this->user(['email' => 'suporte@akop.pro']);

        $this->artisan('akop:superadmin', ['email' => 'suporte@akop.pro'])->assertSuccessful();
        $this->assertTrue($user->refresh()->isSuperadmin());

        $this->artisan('akop:superadmin', ['email' => 'suporte@akop.pro', '--revoke' => true])
            ->assertSuccessful();
        $this->assertFalse($user->refresh()->isSuperadmin());
    }

    /**
     * Setting a flag `isSuperadmin()` would then ignore is worse than a
     * refusal: somebody walks away believing the access exists.
     */
    public function test_the_command_refuses_an_address_outside_the_domains(): void
    {
        $user = $this->user(['email' => 'alguem@example.com']);

        $this->artisan('akop:superadmin', ['email' => 'alguem@example.com'])->assertFailed();

        $this->assertFalse($user->refresh()->is_superadmin);
    }

    public function test_the_command_reports_an_unknown_address(): void
    {
        $this->artisan('akop:superadmin', ['email' => 'ninguem@akop.pro'])->assertFailed();
    }

    /**
     * Revoking is allowed regardless of the domain — it is the direction that
     * takes access away, and refusing it would leave a flag stuck on an address
     * that no longer qualifies.
     */
    public function test_revoking_works_even_for_an_address_outside_the_domains(): void
    {
        $user = $this->superadmin(['email' => 'ex-funcionario@example.com']);

        $this->artisan('akop:superadmin', ['email' => 'ex-funcionario@example.com', '--revoke' => true])
            ->assertSuccessful();

        $this->assertFalse($user->refresh()->is_superadmin);
    }

    /**
     * The column is the one thing no request may write, and it is asserted
     * twice because the two environments refuse differently: with
     * `Model::shouldBeStrict()` on — everywhere but production — an `update()`
     * carrying it throws, and in production the attribute is discarded in
     * silence. Only the second is the guarantee that matters, and only the
     * second is the one a test running with strict mode on would never see.
     */
    public function test_the_flag_cannot_be_mass_assigned(): void
    {
        $user = $this->user(['email' => 'vendedor@akop.pro']);

        $this->assertThrows(
            fn () => $user->update(['is_superadmin' => true]),
            MassAssignmentException::class,
        );

        // Production's shape: strict mode off, the attribute silently dropped.
        Model::preventSilentlyDiscardingAttributes(false);

        $user->update(['is_superadmin' => true, 'name' => 'Tentativa']);

        $this->assertFalse($user->refresh()->is_superadmin);
        $this->assertSame('Tentativa', $user->name);
    }

    /**
     * Support acts by entering an organization, not by outranking the policies
     * that keep organizations apart. A `Gate::before` granting everything would
     * pass this test's first assertion and fail its point entirely — hence the
     * second one.
     */
    public function test_the_role_does_not_grant_every_other_ability(): void
    {
        $superadmin = $this->superadmin();
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->assertTrue($superadmin->can('superadmin'));
        $this->assertFalse($superadmin->can('manage', $stranger));
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'organization_id' => Organization::factory()->create(),
        ]);
    }

    private function superadmin(array $attributes = []): User
    {
        $user = $this->user($attributes + ['email' => 'suporte@akop.pro']);

        $user->forceFill(['is_superadmin' => true])->save();

        return $user;
    }
}
