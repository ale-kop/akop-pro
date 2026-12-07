<?php

namespace Tests\Feature;

use App\Mail\PasswordResetLink;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The account recovery flow, end to end — request the link, follow the token,
 * change the password.
 *
 * Every step runs as a visitor with no session and therefore no tenant, which is
 * exactly where a tenant policy on `users` would lock everyone out (see the
 * premises in `RowLevelSecurityTest`). Nothing here uses `actingAs`: that would
 * set up a tenant the real flow never has.
 */
class PasswordResetTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_sends_the_reset_link_to_a_known_account(): void
    {
        Mail::fake();

        $user = $this->user();

        $this->postJson(route('password.email'), ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('type', 'success');

        Mail::assertQueued(PasswordResetLink::class, fn ($mail) => $mail->hasTo($user->email));
    }

    /**
     * The bug this flow shipped with, and the reason nothing ever surfaced it:
     * the answer above does not vary with the outcome, so an address that
     * failed to match reported success on screen and sent nothing at all.
     *
     * `users.email` is stored lowercase — `User`'s mutator, and the
     * `LOWER(email)` index behind it — while the broker finds the account with
     * a plain `where` on the submitted string, which knows nothing about case.
     * One capital letter was the whole difference between a link and silence,
     * and every assertion in this class submitted `$user->email`, already
     * lowercase: the one casing that could never fail. `NormalizesEmail` on
     * the request is what closes it, and
     * `EmailNormalizationContractTest` is what keeps the next request from
     * reopening it.
     */
    public function test_it_finds_the_account_when_the_address_was_typed_with_capitals(): void
    {
        Mail::fake();

        $user = $this->user();

        $this->postJson(route('password.email'), ['email' => 'Pessoa@Example.com'])
            ->assertOk()
            ->assertJsonPath('type', 'success');

        Mail::assertQueued(PasswordResetLink::class, fn ($mail) => $mail->hasTo($user->email));
    }

    /**
     * The mail itself, in the product's language and livery.
     *
     * Laravel's `ResetPassword` notification renders in English, and nothing
     * about the flow noticed: the toast announcing the mail comes from
     * `lang/pt_BR/passwords.php` and is Portuguese, so the screen read correctly
     * while the inbox did not. A `lang/pt_BR.json` would have fixed the words
     * and left the message looking unlike every other one we send — on the one
     * screen where somebody is already unsure about their account.
     *
     * The negative assertions are the load-bearing half: reverting to the
     * framework notification puts those exact strings back.
     */
    /**
     * The name is pinned, and it carries an apostrophe on purpose.
     *
     * This assertion used to compare the greeting against the raw column while
     * `UserFactory` filled it from `fake()->name()` — and roughly one Faker
     * `en_US` name in eighty is an `O'Conner` or a `D'Amore`. Blade writes those
     * as `O&#039;Conner`, so the test failed about once every eighty runs, on a
     * different machine each time, with a diff that looked like the mail
     * template had broken. A pinned name makes the case run *every* time, and
     * comparing against `e()` asserts the thing that is actually true: a name is
     * user-controlled text going into an HTML mail, and it is escaped on the way
     * in.
     */
    public function test_the_link_arrives_in_pt_br_and_in_the_products_livery(): void
    {
        Mail::fake();

        $user = $this->user(name: "Ana D'Ávila & Filhos");

        $this->postJson(route('password.email'), ['email' => $user->email])->assertOk();

        Mail::assertQueued(PasswordResetLink::class, function (PasswordResetLink $mail) use ($user) {
            $body = $mail->render();

            $this->assertStringContainsString('Redefinição de senha', $mail->envelope()->subject);
            $this->assertStringContainsString('lang="pt-BR"', $body);
            $this->assertStringContainsString('Olá, '.e($user->name), $body);
            $this->assertStringNotContainsString($user->name, $body);
            $this->assertStringContainsString('Redefinir minha senha', $body);
            $this->assertStringContainsString('60 minutos', $body);

            $this->assertStringNotContainsString('You are receiving this email', $body);
            $this->assertStringNotContainsString('Reset Password', $body);
            $this->assertStringNotContainsString('All rights reserved', $body);

            return $mail->hasTo($user->email);
        });
    }

    /**
     * The whole point of the flow answering in one voice: an unknown address
     * gets the very same status and the very same words as a real one. Anything
     * that varies here — a 422, a different message — is a way of finding out
     * who is a customer here, from outside, with no login.
     */
    public function test_an_unknown_email_is_answered_exactly_like_a_known_one(): void
    {
        Mail::fake();

        $known = $this->user();

        $real = $this->postJson(route('password.email'), ['email' => $known->email])->assertOk();
        $invented = $this->postJson(route('password.email'), ['email' => 'ninguem@example.com'])->assertOk();

        $this->assertSame($real->json(), $invented->json());

        // Silence on screen, but nothing actually goes out to an address that
        // has no account behind it.
        Mail::assertQueuedCount(1);
        Mail::assertQueued(PasswordResetLink::class, fn ($mail) => $mail->hasTo($known->email));
    }

    /**
     * The broker throttles a second request within 60s, and being asked to wait
     * only ever happens to an address that exists — so `RESET_THROTTLED` leaks
     * exactly what the message above is hiding. It answers the same way too.
     */
    /**
     * With the handset as identity, an address is something anybody holding
     * the phone can type. A recovery link mailed to one nobody proved would hand
     * the account to whoever typed it — so nothing goes, and the screen answers
     * exactly as it does for an address with no account at all.
     */
    public function test_an_unconfirmed_address_receives_no_recovery_link(): void
    {
        Mail::fake();

        $user = $this->user();
        $user->forceFill(['email_verified_at' => null])->save();

        $this->postJson(route('password.email'), ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', __(Password::RESET_LINK_SENT));

        Mail::assertNothingQueued();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    /**
     * The same rule at the send, for anything that reaches it some other way
     * than the form — `ForgotPasswordController` is one door to it, not the
     * only one the framework has.
     */
    public function test_the_reset_mail_itself_refuses_an_unconfirmed_address(): void
    {
        Mail::fake();

        $user = $this->user();
        $user->forceFill(['email_verified_at' => null])->save();

        $user->sendPasswordResetNotification('qualquer-token');

        Mail::assertNothingQueued();
    }

    public function test_a_throttled_request_does_not_give_the_account_away(): void
    {
        Mail::fake();

        $user = $this->user();

        $first = $this->postJson(route('password.email'), ['email' => $user->email])->assertOk();
        $second = $this->postJson(route('password.email'), ['email' => $user->email])->assertOk();

        $this->assertSame($first->json(), $second->json());

        // The throttle is real — it is only invisible.
        Mail::assertQueuedCount(1);
    }

    public function test_the_reset_form_opens_with_the_token_from_the_link(): void
    {
        $user = $this->user();
        $token = $this->tokenFor($user);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertSee($token, false)
            ->assertSee($user->email, false);
    }

    public function test_it_changes_the_password_and_lets_the_new_one_sign_in(): void
    {
        Event::fake([PasswordReset::class]);

        $user = $this->user();

        $this->postJson(route('password.update'), [
            'token' => $this->tokenFor($user),
            'email' => $user->email,
            'password' => 'senha-nova-forte',
            'password_confirmation' => 'senha-nova-forte',
        ])
            ->assertOk()
            ->assertJsonPath('redirect', route('login.create'));

        // Stored hashed, never in the clear — `forceFill` bypasses $fillable but
        // not the model's `hashed` cast.
        $fresh = User::withoutGlobalScopes()->find($user->id);
        $this->assertTrue(Hash::check('senha-nova-forte', $fresh->password));

        Event::assertDispatched(PasswordReset::class);

        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'senha-nova-forte']));
    }

    /**
     * The old password has to stop working the moment the new one starts — a
     * reset is what someone does after suspecting the old one leaked.
     */
    public function test_the_previous_password_stops_working(): void
    {
        $user = $this->user();

        $this->postJson(route('password.update'), [
            'token' => $this->tokenFor($user),
            'email' => $user->email,
            'password' => 'senha-nova-forte',
            'password_confirmation' => 'senha-nova-forte',
        ])->assertOk();

        $this->assertFalse(Auth::attempt(['email' => $user->email, 'password' => 'senha-de-teste']));
    }

    public function test_it_refuses_an_invalid_token(): void
    {
        $user = $this->user();

        $this->postJson(route('password.update'), [
            'token' => 'token-inventado',
            'email' => $user->email,
            'password' => 'senha-nova-forte',
            'password_confirmation' => 'senha-nova-forte',
        ])->assertStatus(422);

        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'senha-de-teste']));
    }

    /**
     * A stranger with an invented token must not learn from the answer whether
     * the address has an account.
     */
    public function test_an_unknown_address_is_answered_like_a_bad_token(): void
    {
        $answers = collect([$this->user()->email, 'ninguem@empresa.example'])
            ->map(fn (string $email) => $this->postJson(route('password.update'), [
                'token' => 'token-inventado',
                'email' => $email,
                'password' => 'senha-nova-forte',
                'password_confirmation' => 'senha-nova-forte',
            ])->assertStatus(422)->json());

        $this->assertSame($answers[0], $answers[1]);
    }

    /**
     * The token belongs to one e-mail. Without this check, anyone who asked for
     * their own link would hold a token usable against somebody else's account.
     */
    public function test_a_token_issued_for_one_account_does_not_reset_another(): void
    {
        $mine = $this->user('eu@example.com');
        $theirs = $this->user('outro@example.com');

        $this->postJson(route('password.update'), [
            'token' => $this->tokenFor($mine),
            'email' => $theirs->email,
            'password' => 'senha-nova-forte',
            'password_confirmation' => 'senha-nova-forte',
        ])->assertStatus(422);

        $this->assertTrue(Auth::attempt(['email' => $theirs->email, 'password' => 'senha-de-teste']));
    }

    /**
     * Single use: the link lands in an inbox, and an inbox is not a secret that
     * stays fresh.
     */
    public function test_the_token_cannot_be_used_twice(): void
    {
        $user = $this->user();
        $token = $this->tokenFor($user);

        $payload = [
            'token' => $token,
            'email' => $user->email,
            'password' => 'senha-nova-forte',
            'password_confirmation' => 'senha-nova-forte',
        ];

        $this->postJson(route('password.update'), $payload)->assertOk();

        $this->postJson(route('password.update'), [
            ...$payload,
            'password' => 'terceira-senha',
            'password_confirmation' => 'terceira-senha',
        ])->assertStatus(422);

        $this->assertFalse(Auth::attempt(['email' => $user->email, 'password' => 'terceira-senha']));
    }

    public function test_it_refuses_a_new_password_that_does_not_match_its_confirmation(): void
    {
        $user = $this->user();

        $this->postJson(route('password.update'), [
            'token' => $this->tokenFor($user),
            'email' => $user->email,
            'password' => 'senha-nova-forte',
            'password_confirmation' => 'senha-nova-frota',
        ])->assertStatus(422);

        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'senha-de-teste']));
    }

    /**
     * The real token, taken from the notification the user receives — not one
     * minted straight from the broker. It is the only way the assertion above
     * about the link in the e-mail means anything.
     */
    private function tokenFor(User $user): string
    {
        Mail::fake();

        $this->postJson(route('password.email'), ['email' => $user->email])->assertOk();

        $token = null;

        Mail::assertQueued(PasswordResetLink::class, function (PasswordResetLink $mail) use (&$token) {
            $token = (string) str($mail->url)->after('/reset-password/')->before('?');

            return true;
        });

        return $token;
    }

    private function user(string $email = 'pessoa@example.com', ?string $name = null): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => $email,
            'password' => 'senha-de-teste',
            ...$name ? ['name' => $name] : [],
        ]);

        // A visitor who lost their password arrives with no session: no
        // authenticated user, and therefore no organization.
        Auth::logout();
        Tenancy::forget();

        return $user;
    }
}
