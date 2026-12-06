<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Changing your own password from inside the app — the flow
 * `InviteMember`'s docblock has been promising ("who changes it later in Minha
 * conta") while it did not exist. Until now, every salesperson an admin added
 * was using a password somebody else picked and still knows.
 *
 * A password change is what somebody does after suspecting the old one leaked,
 * so half of these tests are about what it *closes*, not about the new hash.
 */
class PasswordChangeTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const CURRENT = 'senha-atual-forte';

    private const NEW = 'senha-nova-forte';

    /**
     * The form is a second `<form>` inside the account-edit modal (`#main-modal`,
     * "Minha conta"), separate from `#profile-form` — sharing one would make
     * "Salvar" on the name/e-mail card post the password fields along with it.
     */
    public function test_the_account_edit_modal_renders_the_password_form(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, 'id="password-form"')
                && str_contains($html, route('profile.password.update', $user))
                && str_contains($html, 'name="current_password"')
                && str_contains($html, 'name="password_confirmation"'));
    }

    public function test_it_changes_the_password(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patchJson(route('profile.password.update', $user), $this->payload())
            ->assertOk()
            ->assertJsonPath('type', 'success');

        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
    }

    public function test_the_new_password_signs_in_and_the_old_one_stops(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patchJson(route('profile.password.update', $user), $this->payload())
            ->assertOk();

        Auth::logout();

        $this->assertFalse(Auth::attempt(['email' => $user->email, 'password' => self::CURRENT]));
        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => self::NEW]));
    }

    /**
     * Holding the session is not the same as knowing the account. An unlocked
     * machine is the ordinary way a session outlives its owner, and the current
     * password is the only thing standing between that and a takeover.
     */
    public function test_it_refuses_a_wrong_current_password(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patchJson(route('profile.password.update', $user), [
                'current_password' => 'nao-e-essa',
                'password' => self::NEW,
                'password_confirmation' => self::NEW,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A senha atual não confere.');

        $this->assertTrue(Hash::check(self::CURRENT, $user->fresh()->password));
    }

    public function test_it_refuses_a_new_password_that_is_unconfirmed_short_or_unchanged(): void
    {
        $user = $this->user();

        // Mistyped confirmation.
        $this->actingAs($user)
            ->patchJson(route('profile.password.update', $user), [
                'current_password' => self::CURRENT,
                'password' => self::NEW,
                'password_confirmation' => 'senha-nova-frota',
            ])
            ->assertStatus(422);

        // Below the minimum the other two ways of setting a password ask for.
        $this->actingAs($user)
            ->patchJson(route('profile.password.update', $user), [
                'current_password' => self::CURRENT,
                'password' => 'curta',
                'password_confirmation' => 'curta',
            ])
            ->assertStatus(422);

        // Not a change at all.
        $this->actingAs($user)
            ->patchJson(route('profile.password.update', $user), [
                'current_password' => self::CURRENT,
                'password' => self::CURRENT,
                'password_confirmation' => self::CURRENT,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A nova senha precisa ser diferente da atual.');

        $this->assertTrue(Hash::check(self::CURRENT, $user->fresh()->password));
    }

    /**
     * You do not get logged out of the browser you just used to change it —
     * `RevokeSessions::exceptThisBrowser()` signs it in again under the new
     * password, which is what tells it apart from all the others.
     */
    public function test_the_session_that_made_the_change_survives(): void
    {
        $user = $this->user();

        // A real sign-in, not `actingAs()`: the session has to carry the login
        // for the guard to resolve it again below, and forgetting the guard is
        // what makes the next request re-read the account. Without it the user
        // the guard memoized before the change answers, and the test passes
        // whether or not this browser was kept.
        Auth::guard('web')->login($user);

        $this->patchJson(route('profile.password.update', $user), $this->payload())
            ->assertOk();

        $this->forgetResolvedUser();

        $this->get(route('profile.show', $user))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    /**
     * The mechanism, not the consequence: `AuthenticateWebSession` compares the
     * hash carried in the session against the user's current one. A session that
     * predates the change carries the old hash and is dropped on its next
     * request — which is every other browser this person was signed in on.
     */
    public function test_a_session_predating_the_change_is_dropped(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->withSession(['password_hash_web' => Hash::make('a-senha-de-antes')])
            ->get(route('profile.show', $user))
            ->assertRedirect(route('login.create'));

        $this->assertGuest();
    }

    /**
     * `UserPolicy::update()` is self-only, so an admin does not reach a
     * teammate's password — the same barrier `ProfileTest` pins for the name and
     * the e-mail.
     *
     * The admin is given the same current password on purpose. `current_password`
     * validates against **whoever is authenticated**, not against the user in the
     * URL, and the FormRequest runs before `authorize()` — with a different
     * password the request would die at 422 and never reach the policy, so the
     * test would be green without proving anything.
     */
    public function test_not_even_an_admin_changes_a_teammates_password(): void
    {
        $admin = $this->user(['role' => UserRole::Admin]);
        $teammate = $this->user(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)
            ->patchJson(route('profile.password.update', $teammate), $this->payload())
            ->assertForbidden();

        $this->assertTrue(Hash::check(self::CURRENT, $teammate->fresh()->password));
    }

    /**
     * From another organization it does not even reach the policy: the global
     * scope on `User` kills the binding, so the answer is 404 and does not
     * confirm the id exists.
     */
    public function test_a_user_from_another_organization_does_not_resolve(): void
    {
        $stranger = $this->user(['organization_id' => Organization::factory()->create()]);

        $this->actingAs(User::factory()->create())
            ->patchJson(route('profile.password.update', $stranger), $this->payload())
            ->assertNotFound();

        $this->assertTrue(Hash::check(self::CURRENT, $stranger->fresh()->password));
    }

    public function test_a_guest_cannot_reach_it(): void
    {
        $user = $this->user();

        $this->patch(route('profile.password.update', $user), $this->payload())
            ->assertRedirect(route('login.create'));

        $this->assertTrue(Hash::check(self::CURRENT, $user->fresh()->password));
    }

    private function payload(): array
    {
        return [
            'current_password' => self::CURRENT,
            'password' => self::NEW,
            'password_confirmation' => self::NEW,
        ];
    }

    private function forgetResolvedUser(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['password' => self::CURRENT]);
    }
}
