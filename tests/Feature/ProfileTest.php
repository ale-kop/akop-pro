<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The profile screen and the only endpoint that lets somebody change their own
 * name and e-mail — the e-mail being the credential they log in with, and unique
 * across the whole table.
 *
 * The avatar half of `ProfileController@update` is covered by `AvatarTest`; this
 * class is the other half, plus who is allowed near either.
 */
class ProfileTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
    }

    public function test_it_shows_the_owner_their_own_profile(): void
    {
        $user = User::factory()->create(['name' => 'Ana Vendedora']);

        $this->actingAs($user)
            ->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Ana Vendedora');
    }

    /**
     * The org mark in the top bar defaults to a tile of initials; only an admin
     * sees the hover affordance to swap it for a logo — a salesperson gets the
     * same tile with no edit control at all.
     */
    public function test_only_an_admin_sees_the_org_logo_upload_control(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('profile.show', $admin))
            ->assertOk()
            ->assertSee('Enviar logo');

        $salesperson = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($salesperson)
            ->get(route('profile.show', $salesperson))
            ->assertOk()
            ->assertDontSee('Enviar logo');
    }

    /**
     * Regression: `data-ak-ajax` must NOT sit on the file input. Clicking the
     * `<label>` synthesizes a click on its associated input to open the native
     * picker, and that click bubbles too — ajax-post.js's delegated click
     * listener would catch it and submit the form with no file attached,
     * before the picker had a chance to open. The trigger for `ajax-post.js`
     * lives on a hidden sibling instead, found only by `auto-submit.js`'s
     * `change`-triggered `requestSubmit()`, never by a click on the input.
     */
    public function test_the_logo_file_input_does_not_carry_the_ajax_click_trigger(): void
    {
        $admin = User::factory()->admin()->create();

        $html = $this->actingAs($admin)
            ->get(route('profile.show', $admin))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<input[^>]*id="org-logo-input"[^>]*data-ak-auto-submit[^>]*>/',
            $html,
        );

        preg_match('/<input[^>]*id="org-logo-input"[^>]*data-ak-auto-submit[^>]*>/', $html, $match);
        $this->assertStringNotContainsString('data-ak-ajax', $match[0]);
    }

    /**
     * Once the organization has a logo it replaces the initials tile; the
     * upload turns into a swap, and a button appears to go back to the
     * initials.
     */
    public function test_the_org_logo_control_offers_to_switch_back_to_initials_once_a_logo_exists(): void
    {
        $admin = User::factory()->admin()->create();

        // Through the real endpoint, like AvatarTest::test_an_admin_stores_the_organization_avatar
        // — a direct addMedia() call here would skip the tenant the RLS policy needs.
        $this->actingAs($admin)
            ->patchJson(route('organization.update'), [
                'name' => $admin->organization->name,
                'avatar' => UploadedFile::fake()->image('logo.png'),
            ])
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('profile.show', $admin))
            ->assertOk()
            ->assertSee('Usar iniciais')
            ->assertSee('Opções')
            ->assertSee('Trocar logo')
            ->assertSee('alt="'.e($admin->organization->name).'"', false)
            ->assertDontSee('Enviar logo');
    }

    /**
     * The name can be hidden once there is a logo, and the choice is the
     * organization's: the whole team sees the same bar afterwards.
     */
    public function test_an_admin_can_hide_the_name_and_everybody_sees_it_hidden(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->organization->update(['name' => 'Nome Secreto Ltda']);
        $salesperson = User::factory()->create(['organization_id' => $admin->organization_id]);

        $response = $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['show_brand_name' => false])
            ->assertOk();

        $response->assertJsonPath('updatableSlots.0.id', 'org-brand-slot');
        $this->assertStringContainsString('Mostrar nome', $response->json('updatableSlots.0.content'));

        $this->assertFalse($admin->organization->fresh()->showsBrandName());
        $this->assertTrue($admin->organization->fresh()->showsBrandMark());

        $this->actingAs($salesperson)
            ->get(route('profile.show', $salesperson))
            ->assertOk()
            ->assertSee('NS')
            ->assertDontSee('Nome Secreto Ltda');
    }

    /**
     * Saving the logo alone must not reset a choice made earlier — the form
     * carries only the field that changed.
     */
    public function test_changing_the_logo_keeps_the_visibility_choice(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['show_brand_name' => false])
            ->assertOk();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['avatar' => UploadedFile::fake()->image('logo.png')])
            ->assertOk();

        $this->assertFalse($admin->organization->fresh()->showsBrandName());
    }

    public function test_the_last_visible_piece_of_the_brand_cannot_be_hidden(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['show_brand_mark' => false])
            ->assertOk();

        // The guard memoizes the user and, with it, the organization it read
        // before the first save; a real second request starts from the database.
        $admin = $admin->fresh();
        $this->app['auth']->forgetGuards();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), ['show_brand_name' => false])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Mantenha o nome ou o logo visível.');

        $this->assertTrue($admin->organization->fresh()->showsBrandName());

        // And the menu does not offer what the request would refuse.
        $this->actingAs($admin)
            ->get(route('profile.show', $admin))
            ->assertOk()
            ->assertSeeInOrder(['Esconder nome', 'disabled'], false)
            ->assertSee('Mostrar ícone');
    }

    public function test_a_salesperson_cannot_change_how_the_brand_is_drawn(): void
    {
        $salesperson = User::factory()->create();

        $this->actingAs($salesperson)
            ->patchJson(route('organization.update'), ['show_brand_name' => false])
            ->assertForbidden();

        $this->get(route('profile.show', $salesperson))
            ->assertOk()
            ->assertDontSee('Opções');
    }

    /**
     * Content for `#main-modal` ("Minha conta" in the header) — same self-only
     * policy as the rest of the page, just returned as `{content: html}`
     * instead of a full view.
     */
    public function test_it_returns_the_account_edit_modal_content_for_its_owner(): void
    {
        $user = User::factory()->create(['name' => 'Ana Vendedora']);

        $this->actingAs($user)
            ->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, 'Ana Vendedora'));
    }

    public function test_not_even_an_admin_opens_a_teammates_account_edit_modal(): void
    {
        $admin = User::factory()->admin()->create();
        $teammate = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)
            ->getJson(route('profile.edit', $teammate))
            ->assertForbidden();
    }

    /**
     * `UserPolicy::view()`/`update()` are `is($user)` — your own profile and
     * nothing else. An admin manages the team through a different permission
     * (`manage`) and does **not** inherit editing a teammate's profile as a
     * bonus; the policy says so in a docblock, and this is what holds it.
     */
    public function test_not_even_an_admin_opens_a_teammates_profile(): void
    {
        $admin = User::factory()->admin()->create();
        $teammate = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)
            ->get(route('profile.show', $teammate))
            ->assertForbidden();

        // A payload that clears validation, so what answers is the policy and
        // not a rule — see the test below for why that distinction matters here.
        $this->actingAs($admin)
            ->patchJson(route('profile.update', $teammate), [
                'name' => 'Renomeado por outro',
                'email' => 'novo-endereco@example.com',
            ])
            ->assertForbidden();

        $this->assertNotSame('Renomeado por outro', $teammate->fresh()->name);
    }

    /**
     * The FormRequest runs before `$this->authorize()`, and
     * `UpdateEmailRequest` ignores `auth()->id()` in its unique rule — not the
     * user in the URL. So an admin posting a teammate's *current* e-mail is
     * turned away by the uniqueness check at 422, before the policy ever speaks.
     *
     * The record is still protected — nothing is written either way, and a
     * payload that passes validation gets the 403 above. What this pins is that
     * `ignore(auth()->id())` is only correct while the policy stays self-only.
     * The day someone lets an admin edit a teammate, that rule starts reporting
     * a collision against the very row being edited, and this test is where it
     * shows up.
     */
    public function test_validation_answers_before_the_policy_on_a_teammates_own_email(): void
    {
        $admin = User::factory()->admin()->create();
        $teammate = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)
            ->patchJson(route('profile.email.update', $teammate), [
                'email' => $teammate->email,
            ])
            ->assertStatus(422);

        $this->assertNull($teammate->fresh()->pending_email);
    }

    /**
     * Someone from another organization does not even reach the policy: `User`
     * carries the `BelongsToOrganization` global scope, so route model binding
     * finds nothing and the request is a 404 — which also does not confirm the
     * id exists.
     */
    public function test_a_user_from_another_organization_does_not_resolve_at_all(): void
    {
        $stranger = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('profile.show', $stranger))
            ->assertNotFound();
    }

    public function test_a_guest_is_sent_to_the_login_form(): void
    {
        $user = User::factory()->create();

        $this->get(route('profile.show', $user))
            ->assertRedirect(route('login.create'));
    }

    /**
     * The e-mail is not saved here any more — it changes through a code
     * (`EmailVerificationTest`).
     */
    public function test_it_updates_the_name(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('profile.update', $user), [
                'name' => 'Ana Maria Vendedora',
            ])
            ->assertOk()
            ->assertJsonPath('type', 'success')
            // Untouched avatar: no header slot needs to move.
            ->assertJsonPath('updatableSlots', []);

        $this->assertSame('Ana Maria Vendedora', $user->fresh()->name);
    }

    /**
     * The account modal's avatar picker now saves the moment a photo is
     * chosen — a full-page `reload` would snap the modal shut mid-edit, so
     * an avatar change instead returns the three `HeaderAvatar` slots
     * (`AvatarTest` covers the avatar upload itself; this pins the shape of
     * the response the header depends on).
     */
    public function test_changing_the_avatar_returns_the_three_header_slots_instead_of_a_reload(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->patchJson(route('profile.update', $user), [
                'avatar' => UploadedFile::fake()->image('foto.jpg'),
            ])
            ->assertOk();

        $response->assertJsonMissingPath('reload');
        $ids = collect($response->json('updatableSlots'))->pluck('id');

        $this->assertEqualsCanonicalizing(
            ['header-avatar-brand', 'header-avatar-trigger', 'header-avatar-popover'],
            $ids->all(),
        );
    }

    /**
     * The unique rule ignores the current user. Without that, confirming an
     * address that is already on the account — one that arrived unconfirmed —
     * would fail on itself.
     */
    public function test_your_own_email_is_not_a_collision(): void
    {
        Mail::fake();
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->patchJson(route('profile.email.update', $user), [
                'email' => $user->email,
            ])
            ->assertOk();

        $this->assertSame($user->email, $user->fresh()->pending_email);
    }

    public function test_it_refuses_an_email_a_teammate_already_uses(): void
    {
        $user = User::factory()->create();
        $teammate = User::factory()->create(['organization_id' => $user->organization_id]);

        $this->actingAs($user)
            ->patchJson(route('profile.email.update', $user), [
                'email' => $teammate->email,
            ])
            ->assertStatus(422);

        $this->assertNull($user->fresh()->pending_email);
    }

    /**
     * `users` is outside RLS and the e-mail is unique across the whole table, not
     * per organization — it is the login credential, and two identical ones would
     * make `Auth::attempt` ambiguous. `Rule::unique` queries the table directly,
     * with no global scope, which is exactly what has to happen here even though
     * the address belongs to an organization this user cannot see.
     */
    public function test_it_refuses_an_email_used_in_another_organization(): void
    {
        $stranger = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'disputado@example.com',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('profile.email.update', $user), [
                'email' => 'disputado@example.com',
            ])
            ->assertStatus(422);

        $this->assertSame('disputado@example.com', $stranger->fresh()->email);
        $this->assertNull($user->fresh()->pending_email);
    }

    public function test_it_refuses_an_empty_name_or_a_malformed_email(): void
    {
        $user = User::factory()->create(['name' => 'Ana']);
        $original = $user->email;

        $this->actingAs($user)
            ->patchJson(route('profile.update', $user), ['name' => ''])
            ->assertStatus(422);

        $this->actingAs($user)
            ->patchJson(route('profile.email.update', $user), ['email' => 'nao-e-email'])
            ->assertStatus(422);

        $fresh = $user->fresh();

        $this->assertSame('Ana', $fresh->name);
        $this->assertSame($original, $fresh->email);
    }

    /**
     * The form renders the avatar, which reads the `media` relation. Binding
     * returns a single model, and strict mode does not arm the lazy-loading
     * guard on those (see CLAUDE.md) — so a missing eager load here would be an
     * extra query nobody notices, in local or in the suite.
     */
    public function test_the_screen_eager_loads_the_avatar_relation(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->get(route('profile.show', $user))
            ->assertOk();

        $this->assertTrue(
            $response->viewData('user')->relationLoaded('media'),
            'A relação media não veio carregada com o perfil.',
        );
    }
}
