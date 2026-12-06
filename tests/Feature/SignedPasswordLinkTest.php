<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The signed link that sets a password — `invitation.create` /
 * `invitation.store`, the one place a password is chosen from an inbox.
 *
 * It began as the team invitation an administrator mailed, so that nobody's
 * credential was ever known by a second person. That invitation is retired —
 * people join from their own handset — and the link now arrives as the
 * *Receber link para criar senha* an account without a password asks for from
 * its profile (`SendPasswordSetupLink`). What it has to hold is unchanged: the
 * signature is the whole authorization, it works once, and it never carries
 * authority over another account.
 */
class SignedPasswordLinkTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const NEW_PASSWORD = 'senha-escolhida-por-mim';

    /**
     * Until the link is used, there is no password to sign in with — and that
     * is framework behaviour, not a check of ours: `validateCredentials()`
     * refuses a null stored hash.
     */
    public function test_an_account_without_a_password_cannot_sign_in_with_one(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $this->assertFalse(Auth::attempt(['email' => $member->email, 'password' => '']));
        $this->assertFalse(Auth::attempt(['email' => $member->email, 'password' => 'qualquer-coisa']));

        $this->postJson(route('login.store'), [
            'email' => $member->email,
            'password' => 'qualquer-coisa',
        ])->assertStatus(422);

        $this->assertGuest();
    }

    public function test_the_signed_link_opens_the_form(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $this->get($this->invitationUrl($member))
            ->assertOk()
            ->assertSee($member->name)
            ->assertSee($member->email)
            ->assertSee('name="password_confirmation"', false);
    }

    public function test_accepting_sets_the_password_and_signs_the_person_in(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $this->postJson($this->invitationUrl($member), [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('goToURL', route('profile.show', $member))
            // `goToURL` alone does nothing: `ajax-post.js` reads it only inside
            // the `reload === 1` branch, so without this the person who has just
            // set their password stays on the invitation form looking at a
            // toast. Asserted next to the URL because the two are one decision.
            ->assertJsonPath('reload', 1);

        $fresh = User::withoutGlobalScopes()->find($member->id);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertTrue($fresh->hasAcceptedInvitation());
        $this->assertAuthenticatedAs($member);
    }

    /**
     * Opening this link at all proves the inbox it was mailed to, so from here
     * on the address counts (`User::mailableAddress()`) — recovery included.
     * `WhatsappSignupEmailTest` holds the same for a WhatsApp sign-up.
     */
    public function test_accepting_also_confirms_the_email(): void
    {
        $member = $this->memberWithoutPassword();
        $this->assertNull($member->email_verified_at);

        Auth::logout();
        Tenancy::forget();

        $this->postJson($this->invitationUrl($member), [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        $this->assertNotNull(User::withoutGlobalScopes()->find($member->id)->email_verified_at);
    }

    public function test_the_new_password_works_on_the_login_form(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $this->postJson($this->invitationUrl($member), [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        Auth::logout();

        $this->assertTrue(Auth::attempt([
            'email' => $member->email,
            'password' => self::NEW_PASSWORD,
        ]));
    }

    public function test_it_refuses_a_password_that_is_short_or_unconfirmed(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $url = $this->invitationUrl($member);

        $this->postJson($url, ['password' => 'curta', 'password_confirmation' => 'curta'])
            ->assertStatus(422);

        $this->postJson($url, [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => 'outra-coisa',
        ])->assertStatus(422);

        $this->assertNull(User::withoutGlobalScopes()->find($member->id)->password);
    }

    /**
     * The signature is the whole authorization here. Route model binding runs
     * with no tenant, and the global scope adds no constraint without one — so
     * unsigned, this endpoint would take a bare user id and set the password of
     * any pending invitation in the database.
     */
    public function test_a_tampered_signature_is_refused(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $this->get($this->invitationUrl($member).'x')
            ->assertRedirect(route('login.create'));

        $this->postJson($this->invitationUrl($member).'x', [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(403);

        $this->assertNull(User::withoutGlobalScopes()->find($member->id)->password);
    }

    public function test_the_link_carries_no_authority_over_another_account(): void
    {
        $mine = $this->memberWithoutPassword();
        $theirs = $this->memberWithoutPassword(['organization_id' => Organization::factory()->create()]);

        Auth::logout();
        Tenancy::forget();

        // Same signature, somebody else's id.
        $swapped = str_replace(
            'convite/'.$mine->id,
            'convite/'.$theirs->id,
            $this->invitationUrl($mine),
        );

        $this->postJson($swapped, [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertStatus(403);

        $this->assertNull(User::withoutGlobalScopes()->find($theirs->id)->password);
    }

    /**
     * Single use, without a token to invalidate: accepting fills the password,
     * and a filled password is what the second visit runs into.
     */
    public function test_the_link_cannot_be_used_twice(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $url = $this->invitationUrl($member);

        $this->postJson($url, [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        Auth::logout();

        // The form is AJAX: the refusal comes back in the app's toast shape with
        // a redirect, not as a bare 302 the JS cannot read.
        $this->postJson($url, [
            'password' => 'terceira-senha-forte',
            'password_confirmation' => 'terceira-senha-forte',
        ])
            ->assertStatus(409)
            ->assertJsonPath('redirect', route('login.create'));

        $this->get($url)->assertRedirect(route('login.create'));

        // The password the person chose is untouched.
        $this->assertTrue(Hash::check(
            self::NEW_PASSWORD,
            User::withoutGlobalScopes()->find($member->id)->password,
        ));
    }

    /**
     * An expired link explains itself instead of returning a bare 403 — it is
     * somebody's first contact with the product.
     */
    public function test_an_expired_link_explains_what_to_do(): void
    {
        $member = $this->memberWithoutPassword();

        Auth::logout();
        Tenancy::forget();

        $expired = URL::temporarySignedRoute(
            'invitation.create',
            now()->subMinute(),
            ['user' => $member->id],
        );

        $this->get($expired)
            ->assertRedirect(route('login.create'))
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'expirou'));
    }

    /**
     * The one way to revoke a link that is already out: remove the person.
     *
     * A signature cannot be cancelled — there is no row to delete, and it stays
     * valid until it expires. That matters when an invitation goes to the wrong
     * address. Route model binding excludes soft-deleted users, so removing the
     * member takes the link down with them, and this is the test that says so.
     */
    public function test_removing_a_member_kills_their_pending_link(): void
    {
        Mail::fake();

        $admin = User::factory()->admin()->create();
        $member = $this->memberWithoutPassword(['organization_id' => $admin->organization_id]);

        $url = $this->invitationUrl($member);

        $this->actingAs($admin)
            ->deleteJson(route('organization.members.destroy', $member))
            ->assertOk();

        Auth::logout();
        Tenancy::forget();

        $this->get($url)->assertNotFound();

        $this->postJson($url, [
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertNotFound();

        $this->assertNull(
            User::withoutGlobalScopes()->withTrashed()->find($member->id)->password,
        );
    }

    private function invitationUrl(User $member): string
    {
        return URL::temporarySignedRoute(
            'invitation.create',
            now()->addDays(7),
            ['user' => $member->id],
        );
    }

    /**
     * An account with no password yet — the person the link is for.
     */
    private function memberWithoutPassword(array $attributes = []): User
    {
        // `create()` writes the column as given, unlike a factory — a model
        // passed as `organization_id` would reach PostgreSQL as JSON.
        $organization = $attributes['organization_id'] ?? User::factory()->create()->organization_id;

        $attributes['organization_id'] = $organization instanceof Organization
            ? $organization->getKey()
            : $organization;

        return User::withoutGlobalScopes()->create($attributes + [
            'role' => UserRole::Salesperson,
            'name' => 'Carla Vendedora',
            'email' => 'carla'.uniqid().'@example.com',
        ]);
    }
}
