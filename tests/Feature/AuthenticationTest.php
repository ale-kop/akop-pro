<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\AssertsWhatsAppLinks;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The door everyone comes through, and the only flow that runs *before* there is
 * a tenant: `SetCurrentOrganization` reads `$request->user()`, so during the
 * login request itself there is no organization set yet. That is the whole
 * reason `users` is left out of RLS (the premises are pinned in
 * `RowLevelSecurityTest`); what is pinned here is the flow that depends on it.
 *
 * The organization side of sign-up lives in `CreateOrganizationTest` — this
 * class does not repeat it.
 */
class AuthenticationTest extends TestCase
{
    use AssertsWhatsAppLinks, RefreshesTenantDatabase;

    public function test_it_signs_in_with_the_right_credentials(): void
    {
        $user = $this->user();

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'senha-de-teste',
        ])
            ->assertOk()
            ->assertJsonPath('redirect', route('profile.show', $user));

        $this->assertAuthenticatedAs($user);
    }

    /**
     * The same one-capital-letter gap `PasswordResetTest` documents, on the
     * door it is loudest at. `Auth::validate()` compares the submitted string
     * to a lowercase column, so this used to answer `auth.failed` for the right
     * password — visible, at least, unlike recovery, which answered success and
     * sent nothing.
     */
    public function test_it_signs_in_when_the_address_was_typed_with_capitals(): void
    {
        $user = $this->user();
        $user->forceFill(['email' => 'ana@empresa.example'])->save();

        $this->postJson(route('login.store'), [
            'email' => 'Ana@Empresa.example',
            'password' => 'senha-de-teste',
        ])->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    /**
     * A wrong password and an e-mail that does not exist have to answer the same
     * thing: anything else turns the login form into a way of finding out who
     * has an account here.
     */
    public function test_it_does_not_tell_a_wrong_password_from_an_unknown_account(): void
    {
        $user = $this->user();

        $wrongPassword = $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'nao-e-essa',
        ])->assertStatus(422);

        $unknownAccount = $this->postJson(route('login.store'), [
            'email' => 'ninguem@example.com',
            'password' => 'senha-de-teste',
        ])->assertStatus(422);

        $this->assertSame($wrongPassword->json('message'), $unknownAccount->json('message'));
        $this->assertGuest();
    }

    /**
     * Session fixation: whoever handed the visitor a session id before the login
     * must not still hold a valid one after it.
     */
    public function test_it_regenerates_the_session_on_sign_in(): void
    {
        $user = $this->user();

        $this->get(route('login.create'))->assertOk();
        $before = session()->getId();

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'senha-de-teste',
        ])->assertOk();

        $this->assertNotSame($before, session()->getId());
    }

    public function test_it_signs_out_and_invalidates_the_session(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->delete(route('login.destroy'))
            ->assertRedirect(route('login.create'));

        $this->assertGuest();
    }

    /**
     * `bootstrap/app.php` overrides `redirectGuestsTo` because this app has no
     * route named `login` — only `login.create`. Without the override, every
     * guest hitting an internal screen would get a RouteNotFoundException instead
     * of the form.
     */
    public function test_a_guest_is_sent_to_the_login_form_not_to_an_error(): void
    {
        $this->get(route('organization.index'))
            ->assertRedirect(route('login.create'));
    }

    public function test_a_guest_asking_for_json_gets_a_401(): void
    {
        $this->getJson(route('organization.index'))
            ->assertUnauthorized();
    }

    /**
     * Every account is created from a handset. The sign-up page's only action
     * is the WhatsApp link with ENTRAR already written — no name, no address,
     * no password — and it names the other door, because the commonest mistake
     * is somebody who was invited founding an organization of their own.
     */
    public function test_the_sign_up_page_offers_only_the_whatsapp_link(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520999990000');

        $this->get(route('register.create'))
            ->assertOk()
            ->assertSee('https://wa.me/5520999990000?text=ENTRAR', false)
            ->assertSee('Criar a conta da minha empresa')
            ->assertSee('Foi convidado para a equipe de alguém?')
            ->assertDontSee('name="password"', false)
            ->assertDontSee('name="email"', false);

        $this->assertWhatsAppLinksOpenElsewhere($this->get(route('register.create'))->getContent());
    }

    /**
     * No route creates an account from an address any more: the web sign-up,
     * the join form and the team screen's "add member" are all gone. Each would
     * be a way to create an account nobody's handset stands behind.
     */
    public function test_no_route_creates_an_account_from_an_address(): void
    {
        foreach (['register.store', 'join.store', 'organization.members.store'] as $name) {
            $this->assertFalse(Route::has($name), "The route {$name} is back.");
        }

        $payload = [
            'name' => 'Joana',
            'email' => 'joana@example.com',
            'email_confirmation' => 'joana@example.com',
            'password' => 'senha-secreta',
            'password_confirmation' => 'senha-secreta',
            'role' => UserRole::Salesperson->value,
        ];

        $this->postJson('/register', $payload)->assertStatus(405);

        // No route has this path for any verb now, so not even a 405.
        $this->actingAs(User::factory()->admin()->create())
            ->postJson('/organization/team', $payload)
            ->assertNotFound();

        $this->assertNull(User::withoutGlobalScope('organization')->firstWhere('email', 'joana@example.com'));
    }

    /**
     * Passport will own `tokens()` when MCP arrives, and two packages cannot
     * share that relation on one model. Sanctum has no consumer, so it stays
     * out: there is no token surface for a password change to forget to revoke.
     */
    public function test_user_carries_no_api_token_trait(): void
    {
        $this->assertNotContains(
            'Laravel\\Sanctum\\HasApiTokens',
            class_uses_recursive(User::class),
        );
        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
    }

    /**
     * The login request runs before any tenant exists — the organization is
     * resolved *from* the user the request is still authenticating. Creating the
     * user through the factory and then leaving the tenant is what reproduces a
     * visitor arriving with a cold session.
     */
    private function user(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'password' => 'senha-de-teste',
        ]);

        Auth::logout();
        Tenancy::forget();

        return $user;
    }
}
