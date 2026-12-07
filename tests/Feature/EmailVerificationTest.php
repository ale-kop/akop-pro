<?php

namespace Tests\Feature;

use App\Actions\Auth\VerifyEmailAddress;
use App\Enums\UserRole;
use App\Mail\EmailAddressChanged;
use App\Mail\EmailVerificationCode;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Putting an address on an account, through a code mailed to it — the *add and
 * verify* flow (README, "The e-mail is optional, and counts only once verified").
 *
 * What these hold: the account's `email` never changes before the code comes
 * back (it is what signs in and what recovery mails, so a typo there would take
 * both); the code is answered only from inside the account; and the verified
 * address the account leaves is told.
 */
class EmailVerificationTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const OLD = 'ana@example.com';

    private const NEW = 'ana.souza@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    public function test_asking_mails_a_code_to_the_new_address_and_changes_nothing_yet(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patchJson(route('profile.email.update', $user), ['email' => self::NEW])
            ->assertOk()
            ->assertJsonPath('inlineValue', self::OLD);

        $fresh = $this->reload($user);

        $this->assertSame(self::OLD, $fresh->email);
        $this->assertSame(self::OLD, $fresh->mailableAddress());
        $this->assertSame(self::NEW, $fresh->pending_email);

        Mail::assertQueued(EmailVerificationCode::class, fn (EmailVerificationCode $mail) => $mail->hasTo(self::NEW)
            && $mail->code === $fresh->email_confirmation_code);
        Mail::assertNotQueued(EmailAddressChanged::class);
    }

    public function test_the_right_code_moves_the_address_and_tells_the_one_it_left(): void
    {
        $user = $this->user();
        $code = $this->requestCode($user, self::NEW);

        $this->actingAs($user)
            ->postJson(route('profile.email.confirm', $user), ['code' => strtolower($code)])
            ->assertOk()
            ->assertJsonPath('type', 'success');

        $fresh = $this->reload($user);

        $this->assertSame(self::NEW, $fresh->email);
        $this->assertSame(self::NEW, $fresh->mailableAddress());
        $this->assertNull($fresh->pending_email);
        $this->assertNull($fresh->email_confirmation_code);

        Mail::assertQueued(EmailAddressChanged::class, fn (EmailAddressChanged $mail) => $mail->hasTo(self::OLD)
            && ! $mail->hasTo(self::NEW)
            && $mail->previousAddress === self::OLD
            && $mail->newAddress === self::NEW);
    }

    public function test_a_wrong_code_changes_nothing(): void
    {
        $user = $this->user();
        $this->requestCode($user, self::NEW);

        $this->actingAs($user)
            ->postJson(route('profile.email.confirm', $user), ['code' => 'ZZZZZZ'])
            ->assertStatus(422);

        $this->assertSame(self::OLD, $this->reload($user)->email);
        Mail::assertNotQueued(EmailAddressChanged::class);
    }

    public function test_an_expired_code_changes_nothing(): void
    {
        $user = $this->user();
        $code = $this->requestCode($user, self::NEW);

        $this->travel(VerifyEmailAddress::CODE_TTL_MINUTES + 1)->minutes();

        $this->actingAs($user)
            ->postJson(route('profile.email.confirm', $user), ['code' => $code])
            ->assertStatus(422);

        $this->assertSame(self::OLD, $this->reload($user)->email);
    }

    public function test_asking_again_replaces_the_code(): void
    {
        $user = $this->user();
        $first = $this->requestCode($user, self::NEW);
        $second = $this->requestCode($user, 'outro@example.com');

        $this->assertFalse(app(VerifyEmailAddress::class)->confirm($this->reload($user), $first));
        $this->assertTrue(app(VerifyEmailAddress::class)->confirm($this->reload($user), $second));
        $this->assertSame('outro@example.com', $this->reload($user)->email);
    }

    /**
     * An account with no address at all gets one, and there is nobody to tell.
     */
    public function test_a_first_address_is_added_without_a_notice(): void
    {
        $user = $this->user(['email' => null, 'email_verified_at' => null]);
        $code = $this->requestCode($user, self::NEW);

        $this->actingAs($user)
            ->postJson(route('profile.email.confirm', $user), ['code' => $code])
            ->assertOk();

        $this->assertSame(self::NEW, $this->reload($user)->mailableAddress());
        Mail::assertNotQueued(EmailAddressChanged::class);
    }

    /**
     * An address that arrived some other way — a WhatsApp sign-up, an
     * administrator's typing — is confirmed by sending a code to itself.
     */
    public function test_an_unconfirmed_address_on_the_account_is_confirmed_in_place(): void
    {
        $user = $this->user(['email_verified_at' => null]);
        $this->assertNull($user->mailableAddress());

        $code = $this->requestCode($user, self::OLD);

        $this->actingAs($user)
            ->postJson(route('profile.email.confirm', $user), ['code' => $code])
            ->assertOk();

        $this->assertSame(self::OLD, $this->reload($user)->mailableAddress());
        Mail::assertNotQueued(EmailAddressChanged::class);
    }

    public function test_the_confirmed_address_is_not_asked_for_again(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patchJson(route('profile.email.update', $user), ['email' => self::OLD])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Esse já é o e-mail confirmado da sua conta.');

        Mail::assertNotQueued(EmailVerificationCode::class);
    }

    /**
     * Refusing it here would tell anybody signed in who else has an account.
     * The code goes to the address, and only its reader can go further.
     */
    public function test_asking_for_an_address_another_account_holds_is_answered_like_any_other(): void
    {
        $user = $this->user();
        User::factory()->create(['email' => self::NEW]);

        $this->actingAs($user)
            ->patchJson(route('profile.email.update', $user), ['email' => 'Ana.Souza@Example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'Enviamos um código para '.self::NEW.'. Digite-o aqui para confirmar.');

        Mail::assertQueued(EmailVerificationCode::class, fn (EmailVerificationCode $mail) => $mail->hasTo(self::NEW));
        $this->assertSame(self::OLD, $this->reload($user)->email);
    }

    /**
     * Held by another account, before or while the code was on its way. Said to the person who just proved
     * the inbox, which makes the address theirs to be told about.
     */
    public function test_an_address_taken_while_the_code_travelled_is_refused_and_dropped(): void
    {
        $user = $this->user();
        $code = $this->requestCode($user, self::NEW);

        User::factory()->create(['email' => self::NEW]);

        $this->actingAs($user)
            ->postJson(route('profile.email.confirm', $user), ['code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Esse e-mail já está em outra conta do AKOP Pro.');

        $fresh = $this->reload($user);
        $this->assertSame(self::OLD, $fresh->email);
        $this->assertNull($fresh->pending_email);
    }

    /**
     * The code is answered only from the account it changes. An administrator
     * who types their own address onto a member receives the code — and still
     * cannot use it, because there is nowhere to type it but the member's own
     * session.
     */
    public function test_nobody_but_the_owner_asks_for_or_answers_a_code(): void
    {
        $admin = $this->user(['role' => UserRole::Admin, 'email' => 'admin@example.com']);
        $member = $this->user(['organization_id' => $admin->organization_id]);
        $code = $this->requestCode($member, 'admin-pessoal@example.com');

        $this->actingAs($admin)
            ->patchJson(route('profile.email.update', $member), ['email' => 'outra@example.com'])
            ->assertForbidden();

        $this->actingAs($admin)
            ->postJson(route('profile.email.confirm', $member), ['code' => $code])
            ->assertForbidden();

        $this->assertSame(self::OLD, $this->reload($member)->email);
    }

    /**
     * The generic profile save used to write the address straight onto the
     * account. Carrying it there now would be a way around the code.
     */
    public function test_the_profile_save_no_longer_writes_the_address(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patchJson(route('profile.update', $user), ['name' => 'Ana Souza', 'email' => self::NEW])
            ->assertOk();

        $fresh = $this->reload($user);
        $this->assertSame('Ana Souza', $fresh->name);
        $this->assertSame(self::OLD, $fresh->email);
    }

    public function test_the_account_modal_says_a_code_is_outstanding(): void
    {
        $user = $this->user();
        $this->requestCode($user, self::NEW);

        $this->actingAs($user)
            ->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, 'Confirme o novo e-mail')
                && str_contains($html, self::NEW)
                && str_contains($html, route('profile.email.confirm', $user)));
    }

    public function test_the_account_modal_says_an_address_is_unconfirmed(): void
    {
        $user = $this->user(['email_verified_at' => null]);

        $this->actingAs($user)
            ->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, 'E-mail não confirmado')
                && str_contains($html, 'Enviar código de confirmação'));
    }

    /**
     * With no confirmed address, the password reset is the only way back from
     * a lost handset (README, "Losing the handset"), so the empty field says
     * what it is for.
     */
    public function test_the_account_modal_says_why_an_address_is_worth_adding(): void
    {
        $user = $this->user(['email' => null, 'email_verified_at' => null]);

        $this->actingAs($user)
            ->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, 'Confirme um e-mail para recuperar a senha mesmo se perder o celular.'));
    }

    public function test_a_guest_reaches_neither_endpoint(): void
    {
        $user = $this->user();

        $this->patch(route('profile.email.update', $user), ['email' => self::NEW])
            ->assertRedirect(route('login.create'));
        $this->post(route('profile.email.confirm', $user), ['code' => 'ABCDEF'])
            ->assertRedirect(route('login.create'));

        Mail::assertNothingQueued();
    }

    /**
     * The one-off that keeps recovery working for the accounts it already
     * worked for. Positive criterion — a password — so an invitation nobody
     * accepted, whose address nothing proved, stays unconfirmed.
     */
    public function test_the_grandfathering_migration_confirms_only_accounts_with_a_password(): void
    {
        $withPassword = $this->user(['email_verified_at' => null, 'created_at' => '2026-03-10 09:00:00']);
        $pendingInvitation = $this->user(['email' => 'convite@example.com', 'email_verified_at' => null, 'password' => null]);

        (require database_path('migrations/2026_10_22_091039_verify_emails_recovery_already_trusts.php'))->up();

        $this->assertSame('2026-03-10 09:00:00', $this->reload($withPassword)->email_verified_at->toDateTimeString());
        $this->assertNull($this->reload($pendingInvitation)->email_verified_at);
    }

    private function requestCode(User $user, string $address): string
    {
        app(VerifyEmailAddress::class)->request($this->reload($user), $address);

        return $this->reload($user)->email_confirmation_code;
    }

    private function reload(User $user): User
    {
        return User::withoutGlobalScope('organization')->findOrFail($user->id);
    }

    private function user(array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['email' => self::OLD]);

        Tenancy::useId($user->organization_id);

        return $user;
    }
}
