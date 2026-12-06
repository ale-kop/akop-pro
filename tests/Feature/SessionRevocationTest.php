<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Auth\RevokeSessions;
use App\Enums\UserRole;
use App\Http\Middleware\EndRevokedSessions;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The lever that ends a person's other sessions — `RevokeSessions`, the stamp
 * `StampSessionSignIn` writes, and `EndRevokedSessions` comparing the two.
 *
 * Laravel's own lever compares a password hash and does nothing for an account
 * without one, which is what every handset-only account will be. So the
 * mechanism tests below run on an account with **no password**: on one with a
 * password, `AuthenticateWebSession` would drop some of these sessions by itself
 * and the tests could pass without the stamp doing anything.
 *
 * "Another browser" is the test client's session saved aside and put back
 * later (`browser()`/`switchTo()`): one container serves every request here,
 * so two browsers are two snapshots of the one session store. Every switch
 * forgets the guards, which memoize the user they resolved — without that, a
 * dropped session would keep answering 200 from memory.
 */
class SessionRevocationTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_a_session_signed_in_before_a_revocation_is_dropped(): void
    {
        $user = $this->passwordless();
        $this->signIn($user);

        $this->get(route('profile.show', $user))->assertOk();

        app(RevokeSessions::class)->handle($user);
        $this->forgetResolvedUser();

        $this->get(route('profile.show', $user))->assertRedirect(route('login.create'));
        $this->assertGuest();
    }

    /**
     * Every session from before the lever shipped carries no stamp. Counting it
     * as current would leave exactly the sessions nobody accounted for alive
     * across their own revocation.
     */
    public function test_a_session_with_no_stamp_is_dropped_once_anything_was_revoked(): void
    {
        $user = $this->passwordless();

        app(RevokeSessions::class)->handle($user);

        $this->withSession([Auth::guard('web')->getName() => $user->id])
            ->get(route('profile.show', $user))
            ->assertRedirect(route('login.create'));

        $this->assertGuest();
    }

    /**
     * The other half of the rule above: while the column is null nothing is
     * compared, so shipping the lever signs nobody out.
     */
    public function test_a_session_with_no_stamp_survives_while_nothing_was_revoked(): void
    {
        $user = $this->passwordless();

        $this->withSession([Auth::guard('web')->getName() => $user->id])
            ->get(route('profile.show', $user))
            ->assertOk();
    }

    public function test_a_session_signed_in_after_the_revocation_survives(): void
    {
        $user = $this->passwordless();

        app(RevokeSessions::class)->handle($user);

        $this->signIn($this->reload($user));

        $this->get(route('profile.show', $user))->assertOk();
    }

    /**
     * A whole-second column would let this one through: signed in and revoked
     * within the same second, it would compare equal and survive.
     */
    public function test_a_session_signed_in_the_same_second_before_the_revocation_is_dropped(): void
    {
        $this->travelTo(now()->startOfSecond()->addMilliseconds(100));

        $user = $this->passwordless();
        $this->signIn($user);

        $this->travelTo(now()->addMilliseconds(500));

        app(RevokeSessions::class)->handle($user);
        $this->forgetResolvedUser();

        $this->get(route('profile.show', $user))->assertRedirect(route('login.create'));
    }

    /**
     * "Lembrar de mim" signs a browser back in from a cookie, on whatever
     * request comes first after its session is gone — and that sign-in writes a
     * fresh stamp, which would survive the revocation it came after. Rotating
     * `remember_token` is what turns the cookie off.
     */
    public function test_a_remember_me_cookie_does_not_sign_a_dropped_browser_back_in(): void
    {
        $user = User::factory()->create(['password' => 'senha-forte-de-teste']);
        Tenancy::useId($user->organization_id);

        $recaller = Auth::guard('web')->getRecallerName();

        $cookie = $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'senha-forte-de-teste',
            'remember' => true,
        ])->assertOk()->getCookie($recaller)->getValue();

        // The cookie on its own signs the browser in — otherwise the assertion
        // at the end would be green for the wrong reason.
        $this->switchTo([]);
        $this->withCookie($recaller, $cookie)->get(route('profile.show', $user))->assertOk();
        $this->assertAuthenticatedAs($user);

        app(RevokeSessions::class)->handle($this->reload($user));

        $this->switchTo([]);
        $this->withCookie($recaller, $cookie)
            ->get(route('profile.show', $user))
            ->assertRedirect(route('login.create'));

        $this->assertGuest();
    }

    public function test_the_profile_button_ends_the_other_browsers_and_keeps_this_one(): void
    {
        $user = $this->passwordless();

        $this->signIn($user);
        $notebook = $this->browser();

        $this->switchTo([]);
        $this->signIn($user);

        $this->deleteJson(route('profile.sessions.destroy', $user))
            ->assertOk()
            ->assertJsonPath('type', 'success');

        $this->forgetResolvedUser();
        $this->get(route('profile.show', $user))->assertOk();

        $this->switchTo($notebook);
        $this->get(route('profile.show', $user))->assertRedirect(route('login.create'));
    }

    /**
     * `UserPolicy::update()` is self-only. An administrator ending a teammate's
     * sessions is not something the team screen offers, and this endpoint does
     * not either.
     */
    public function test_not_even_an_admin_ends_a_teammates_sessions(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $teammate = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)
            ->deleteJson(route('profile.sessions.destroy', $teammate))
            ->assertForbidden();

        $this->assertNull($this->revokedAt($teammate));
    }

    public function test_a_guest_cannot_reach_the_button(): void
    {
        $user = $this->passwordless();

        $this->delete(route('profile.sessions.destroy', $user))
            ->assertRedirect(route('login.create'));

        $this->assertNull($this->revokedAt($user));
    }

    public function test_the_account_modal_offers_the_button(): void
    {
        $user = $this->passwordless();
        $this->signIn($user);

        $this->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, route('profile.sessions.destroy', $user))
                && str_contains($html, 'Sair dos outros dispositivos'));
    }

    /**
     * Unpairing is what somebody does about a handset they no longer hold, so
     * what it signed in should not outlive the pairing.
     */
    public function test_unpairing_ends_the_other_browsers_and_keeps_this_one(): void
    {
        $user = $this->paired('5520988880001');

        $this->signIn($user);
        $notebook = $this->browser();

        $this->switchTo([]);
        $this->signIn($user);

        $this->deleteJson(route('profile.whatsapp.destroy', $user))->assertOk();

        $this->forgetResolvedUser();
        $this->get(route('profile.show', $user))->assertOk();

        $this->switchTo($notebook);
        $this->get(route('profile.show', $user))->assertRedirect(route('login.create'));
    }

    /**
     * Pairing a different handset is how somebody recovers from losing the old
     * one. It arrives on the webhook, which has no browser to keep, so every
     * session goes.
     */
    public function test_pairing_a_different_handset_ends_every_session(): void
    {
        $user = $this->paired('5520988880001');

        $this->signIn($user);
        $this->claim($user, '5520912345678');
        $this->forgetResolvedUser();

        $this->get(route('profile.show', $user))->assertRedirect(route('login.create'));
    }

    /**
     * Meta sends a Brazilian mobile with or without its 9th digit. The same
     * line in its other spelling is not a new handset, and signing somebody out
     * over it would be the lever firing on noise.
     */
    public function test_pairing_the_same_handset_in_its_other_spelling_ends_nothing(): void
    {
        $user = $this->paired('5520988880001');

        $this->signIn($user);
        $this->claim($user, '552088880001');
        $this->forgetResolvedUser();

        $this->get(route('profile.show', $user))->assertOk();
        $this->assertNull($this->revokedAt($user));
    }

    public function test_a_first_pairing_ends_nothing(): void
    {
        $user = $this->passwordless();

        $this->signIn($user);
        $this->claim($user, '5520988880001');
        $this->forgetResolvedUser();

        $this->get(route('profile.show', $user))->assertOk();
        $this->assertNull($this->revokedAt($user));
    }

    private function claim(User $user, string $from): void
    {
        $code = app(PairSellerNumber::class)->issue($user);

        // The webhook has no tenant, and the claim must not need one.
        Tenancy::forget();

        $this->assertNotNull(app(PairSellerNumber::class)->claim($code, $from));
    }

    /**
     * Signs in through the guard, which fires `Login` the way every real
     * sign-in does — unlike `actingAs()`, which writes no stamp. It is also how
     * the handset sign-in will open a session for an account with no password.
     */
    private function signIn(User $user): void
    {
        $this->forgetResolvedUser();

        Auth::guard('web')->login($user);

        $this->assertIsInt(session(EndRevokedSessions::STAMP));
    }

    /**
     * @return array<string, mixed>
     */
    private function browser(): array
    {
        return session()->all();
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function switchTo(array $session): void
    {
        session()->flush();
        session()->put($session);

        $this->forgetResolvedUser();
    }

    private function reload(User $user): User
    {
        return User::withoutGlobalScope('organization')->findOrFail($user->id);
    }

    private function revokedAt(User $user): mixed
    {
        return $this->reload($user)->sessions_revoked_at;
    }

    private function forgetResolvedUser(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function passwordless(): User
    {
        $user = User::factory()->create(['password' => null]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function paired(string $number): User
    {
        $user = $this->passwordless();

        $user->forceFill(['whatsapp_number' => $number, 'whatsapp_verified_at' => now()])->save();

        return $user;
    }
}
