<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\AlertHasNoRecipient;
use App\Mail\WhatsappNumberSilent;
use App\Mail\WhatsappTokenExpiring;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

class CheckWhatsAppTokensTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_reports_nothing_when_no_token_is_close_to_expiring(): void
    {
        $this->account('SEM-VALIDADE', null);
        $this->account('VENCE-DEPOIS', now()->addMonth());

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('No WhatsApp tokens expiring')
            ->assertExitCode(Command::SUCCESS);
    }

    /**
     * The command runs with no tenant, from the scheduler: under RLS it only
     * sees the accounts through the SECURITY DEFINER function. Without it, it
     * would pass green exactly when an account is about to stop.
     */
    public function test_it_finds_accounts_expiring_across_every_organization(): void
    {
        $this->account('VENCE-EM-BREVE', now()->addDays(2));
        $this->account('DE-OUTRA-ORGANIZACAO', now()->addDays(3));

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('VENCE-EM-BREVE')
            ->expectsOutputToContain('DE-OUTRA-ORGANIZACAO')
            // Expiring, but still working: not a failure.
            ->assertExitCode(Command::SUCCESS);
    }

    /**
     * An already-stopped account has to show up in the scheduler's monitoring,
     * not just in the log — hence the exit code.
     */
    public function test_it_fails_when_a_token_has_already_expired(): void
    {
        $this->account('ALREADY-STOPPED', now()->subDay());

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('EXPIRED')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_it_leaves_no_tenant_behind(): void
    {
        $this->account('ALREADY-STOPPED', now()->subDay());

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        $this->assertNull(Tenancy::current());
    }

    public function test_the_expiration_window_is_configurable(): void
    {
        $this->account('VENCE-EM-20-DIAS', now()->addDays(20));

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('No WhatsApp tokens expiring')
            ->assertExitCode(Command::SUCCESS);

        $this->artisan('whatsapp:check-tokens', ['--days' => 30])
            ->expectsOutputToContain('VENCE-EM-20-DIAS')
            ->assertExitCode(Command::SUCCESS);
    }

    /**
     * The warning is only useful if it reaches someone who can act — the log is
     * for us, the e-mail is for the admin who redoes Embedded Signup.
     */
    public function test_it_queues_a_warning_to_the_admins_of_the_organization(): void
    {
        Mail::fake();

        $account = $this->account('VENCE-EM-BREVE', now()->addDays(2));
        $admin = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);
        $salesperson = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Salesperson,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($admin->email)
            && $mail->wabaId === 'VENCE-EM-BREVE'
            && $mail->expired === false);

        Mail::assertNotQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($salesperson->email));
    }

    /**
     * Renewing is Embedded Signup run again from the line owner's handset, on
     * their own home — so they get the copy that links there, and the
     * administrator gets the one naming whose line it is. /organizacao has no
     * button to reconnect, and the e-mail used to send everybody there.
     */
    public function test_the_line_owner_is_sent_to_their_own_home_and_the_admin_is_told_whose_line_it_is(): void
    {
        Mail::fake();

        $account = $this->account('VENCE-EM-BREVE', now()->subDay());
        $owner = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Salesperson,
            'name' => 'Marina Souza',
        ]);
        $this->lineOn($account, $owner, '+55 20 98888-7777');
        $admin = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);
        $colleague = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Salesperson,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($owner->email)
            && $mail->toLineOwner()
            && $mail->recipientName === 'Marina'
            && $mail->reconnectUrl === route('profile.show', ['user' => $owner, 'abrir' => 'whatsapp']));

        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($admin->email)
            && ! $mail->toLineOwner()
            && $mail->lines === [['number' => '+55 20 98888-7777', 'owner' => 'Marina Souza']]);

        Mail::assertNotQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($colleague->email));
        Mail::assertQueuedCount(2);
    }

    /**
     * An administrator who owns the line is the one who acts: one e-mail, the
     * one that links to the reconnection.
     */
    public function test_an_admin_who_owns_the_line_gets_only_the_owners_copy(): void
    {
        Mail::fake();

        $account = $this->account('VENCE-EM-BREVE', now()->addDays(2));
        $admin = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);
        $this->lineOn($account, $admin, '+55 20 97777-6666');

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueuedCount(1);
        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($admin->email) && $mail->toLineOwner());
    }

    /**
     * An owner with no confirmed address cannot be told, so the alert is not
     * reported as unreachable while an administrator can still be.
     */
    public function test_an_owner_with_no_confirmed_address_leaves_the_admins_warned(): void
    {
        Mail::fake();
        Exceptions::fake();

        $account = $this->account('VENCE-EM-BREVE', now()->addDays(2));
        $owner = User::factory()->unverified()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Salesperson,
        ]);
        $this->lineOn($account, $owner, '+55 20 96666-5555');
        $admin = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueuedCount(1);
        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($admin->email) && ! $mail->toLineOwner());
        Exceptions::assertNotReported(AlertHasNoRecipient::class);
    }

    /**
     * An unconfirmed address receives nothing, so an administrator who has
     * only that is skipped — and the ones who can be reached still are.
     */
    public function test_an_admin_with_no_confirmed_address_is_skipped(): void
    {
        Mail::fake();

        $account = $this->account('VENCE-EM-BREVE', now()->addDays(2));
        $reachable = User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);
        $unconfirmed = User::factory()->unverified()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($reachable->email));
        Mail::assertNotQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->hasTo($unconfirmed->email));
    }

    /**
     * A token alert that reaches nobody is the outage it exists to announce,
     * only quieter — so it is reported to us instead of swallowed.
     */
    public function test_an_alert_nobody_can_receive_is_reported(): void
    {
        Mail::fake();
        Exceptions::fake();

        $account = $this->account('VENCE-EM-BREVE', now()->addDays(2));
        User::factory()->unverified()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertNothingQueued();
        Exceptions::assertReported(fn (AlertHasNoRecipient $e) => str_contains($e->getMessage(), "organization #{$account->organization_id}"));
    }

    public function test_it_says_the_connection_already_expired(): void
    {
        Mail::fake();

        $account = $this->account('ALREADY-STOPPED', now()->subDay());
        User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->expired === true);
    }

    /**
     * The command runs daily; the expiry does not change daily. Without
     * throttling, the week before expiry would become seven identical e-mails.
     */
    public function test_it_does_not_warn_the_same_account_twice_in_the_same_state(): void
    {
        Mail::fake();

        $account = $this->account('VENCE-EM-BREVE', now()->addDays(2));
        User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');
        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueuedCount(1);
    }

    /**
     * But the flip from "will expire" to "has expired" is new news: it has a
     * throttle key of its own, otherwise the warning that matters most would be
     * swallowed by the previous one.
     */
    public function test_the_expired_warning_is_not_swallowed_by_the_expiring_one(): void
    {
        Mail::fake();

        $account = $this->account('VIRA-O-ESTADO', now()->addDays(2));
        User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        // Under RLS the write is filtered too: with no tenant, the update does
        // not find the row and passes silently.
        Tenancy::useId($account->organization_id);

        WhatsappAccount::withoutGlobalScopes()
            ->whereKey($account->getKey())
            ->update(['token_expires_at' => now()->subDay()]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueuedCount(2);
        Mail::assertQueued(WhatsappTokenExpiring::class, fn ($mail) => $mail->expired === true);
    }

    /**
     * Mail::fake() does not render the Blade: without this, an error in the view
     * would only surface when the worker actually tried to send.
     */
    public function test_the_warning_renders_in_both_states(): void
    {
        $expiring = new WhatsappTokenExpiring('Acme', 'WABA-1', now()->addDays(2), false);
        $expired = new WhatsappTokenExpiring('Acme', 'WABA-1', now()->subDay(), true);

        $this->assertStringContainsString('WABA-1', $expiring->render());
        $this->assertStringContainsString('expira', $expiring->envelope()->subject);

        $this->assertStringContainsString('não estão saindo', $expired->render());
        $this->assertSame('Sua conexão do WhatsApp expirou', $expired->envelope()->subject);
    }

    /**
     * Neither copy may send anybody to reconnect on /organizacao, which has no
     * button for it: the owner's links into their own home, the
     * administrator's names whose line it is.
     */
    public function test_each_copy_says_who_reconnects_and_where(): void
    {
        $toOwner = (new WhatsappTokenExpiring('Acme', 'WABA-1', now()->subDay(), true,
            recipientName: 'Marina',
            reconnectUrl: 'https://akop.test/perfil/7?abrir=whatsapp',
        ))->render();

        $this->assertStringContainsString('Olá, Marina!', $toOwner);
        $this->assertStringContainsString('href="https://akop.test/perfil/7?abrir=whatsapp"', $toOwner);
        $this->assertStringContainsString('é feito por você', $toOwner);
        $this->assertStringNotContainsString('em <strong>Organização</strong>', $toOwner);

        $toAdmin = (new WhatsappTokenExpiring('Acme', 'WABA-1', now()->subDay(), true,
            lines: [
                ['number' => '+55 20 98888-7777', 'owner' => 'Marina Souza'],
                ['number' => '+55 20 95555-4444', 'owner' => null],
            ],
        ))->render();

        $this->assertStringContainsString('Olá, Acme!', $toAdmin);
        $this->assertStringContainsString('<strong>Marina Souza</strong>, e é essa pessoa quem reconecta', $toAdmin);
        $this->assertStringContainsString('<strong>+55 20 95555-4444</strong> ainda não tem dono', $toAdmin);
        $this->assertStringContainsString(route('organization.index').'#organization-whatsapp', $toAdmin);
        $this->assertStringNotContainsString('é feito por você', $toAdmin);
    }

    public function test_no_mail_keeps_the_command_silent(): void
    {
        Mail::fake();

        $account = $this->account('ALREADY-STOPPED', now()->subDay());
        User::factory()->create([
            'organization_id' => $account->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens', ['--no-mail' => true]);

        Mail::assertNothingQueued();
    }

    public function test_it_reports_nothing_when_no_number_has_gone_silent(): void
    {
        $this->number('1111', now());
        $this->number('2222', null);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('No WhatsApp numbers silent')
            ->assertExitCode(Command::SUCCESS);
    }

    /**
     * `token_expires_at` cannot see the connection dropping from the app not
     * being reopened on the phone every ≤14 days — this is the check that
     * catches it instead, and it has to sweep every organization the same way
     * the token check does.
     */
    public function test_it_finds_numbers_gone_silent_across_every_organization(): void
    {
        $this->number('SEM-EVENTO-HA-DIAS', now()->subDays(15));
        $this->number('DE-OUTRA-ORGANIZACAO', now()->subDays(20));

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('SEM-EVENTO-HA-DIAS')
            ->expectsOutputToContain('DE-OUTRA-ORGANIZACAO')
            ->assertExitCode(Command::FAILURE);
    }

    /**
     * No `last_event_at` at all means the number never showed a sign of life to
     * begin with — there is no baseline to call it "gone quiet".
     */
    public function test_it_ignores_a_number_that_never_had_any_event(): void
    {
        $this->number('NUNCA-TEVE-EVENTO', null);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('No WhatsApp numbers silent')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_a_recently_active_number_is_not_flagged(): void
    {
        $this->number('ATIVO-HOJE', now());

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('No WhatsApp numbers silent')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_the_silence_threshold_is_configurable(): void
    {
        $this->number('CALADO-HA-5-DIAS', now()->subDays(5));

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens')
            ->expectsOutputToContain('No WhatsApp numbers silent')
            ->assertExitCode(Command::SUCCESS);

        $this->artisan('whatsapp:check-tokens', ['--silent-days' => 3])
            ->expectsOutputToContain('CALADO-HA-5-DIAS')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_it_queues_a_silence_warning_to_the_admins_of_the_organization(): void
    {
        Mail::fake();

        $number = $this->number('CALADO', now()->subDays(15));
        $admin = User::factory()->create([
            'organization_id' => $number->organization_id,
            'role' => UserRole::Admin,
        ]);
        $salesperson = User::factory()->create([
            'organization_id' => $number->organization_id,
            'role' => UserRole::Salesperson,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueued(WhatsappNumberSilent::class, fn ($mail) => $mail->hasTo($admin->email)
            && $mail->numberLabel === $number->display_phone_number);

        Mail::assertNotQueued(WhatsappNumberSilent::class, fn ($mail) => $mail->hasTo($salesperson->email));
    }

    /**
     * Only the phone's holder can open the WhatsApp Business app on it, so the
     * line's owner gets the copy linking to their own home, and the
     * administrator the one naming whose line it is.
     */
    public function test_the_silence_warning_reaches_the_lines_owner_and_names_them_to_the_admin(): void
    {
        Mail::fake();

        $number = $this->number('CALADO', now()->subDays(15));
        $owner = $number->user;
        $owner->forceFill(['name' => 'Marina Souza', 'role' => UserRole::Salesperson])->save();
        $admin = User::factory()->create([
            'organization_id' => $number->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueuedCount(2);
        Mail::assertQueued(WhatsappNumberSilent::class, fn ($mail) => $mail->hasTo($owner->email)
            && $mail->recipientName === 'Marina'
            && $mail->reconnectUrl === route('profile.show', ['user' => $owner, 'abrir' => 'whatsapp']));
        Mail::assertQueued(WhatsappNumberSilent::class, fn ($mail) => $mail->hasTo($admin->email)
            && $mail->reconnectUrl === null
            && $mail->ownerName === 'Marina Souza');
    }

    public function test_an_admin_who_owns_the_silent_line_gets_only_the_owners_copy(): void
    {
        Mail::fake();

        $number = $this->number('CALADO', now()->subDays(15));
        $number->user->forceFill(['role' => UserRole::Admin])->save();

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueuedCount(1);
        Mail::assertQueued(WhatsappNumberSilent::class, fn ($mail) => $mail->hasTo($number->user->email)
            && $mail->reconnectUrl !== null);
    }

    public function test_each_silence_copy_says_who_acts_and_where(): void
    {
        $toOwner = (new WhatsappNumberSilent('Acme', '+55 20 98888-7777', now()->subDays(12), 10,
            recipientName: 'Marina',
            reconnectUrl: 'https://akop.test/perfil/7?abrir=whatsapp',
        ))->render();

        $this->assertStringContainsString('Olá, Marina!', $toOwner);
        $this->assertStringContainsString('href="https://akop.test/perfil/7?abrir=whatsapp"', $toOwner);
        $this->assertStringContainsString('no seu celular', $toOwner);
        $this->assertStringNotContainsString('em <strong>Organização</strong>', $toOwner);

        $toAdmin = (new WhatsappNumberSilent('Acme', '+55 20 98888-7777', now()->subDays(12), 10,
            ownerName: 'Marina Souza',
        ))->render();

        $this->assertStringContainsString('<strong>Marina Souza</strong>, e é essa pessoa quem resolve', $toAdmin);
        $this->assertStringContainsString(route('organization.index').'#organization-whatsapp', $toAdmin);
        $this->assertStringNotContainsString('em <strong>Organização</strong>', $toAdmin);

        $noOwner = (new WhatsappNumberSilent('Acme', '+55 20 98888-7777', now()->subDays(12), 10))->render();

        $this->assertStringContainsString('ainda não tem dono', $noOwner);
    }

    /**
     * The command runs daily, but silence does not change daily. Without
     * throttling, ten days of silence would become ten identical e-mails.
     */
    public function test_it_does_not_warn_the_same_number_twice(): void
    {
        Mail::fake();

        $number = $this->number('CALADO', now()->subDays(15));
        User::factory()->create([
            'organization_id' => $number->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens');

        // The line's owner and the administrator, once each.
        Mail::assertQueuedCount(2);

        $this->artisan('whatsapp:check-tokens');

        Mail::assertQueuedCount(2);
    }

    public function test_no_mail_keeps_the_silence_warning_out(): void
    {
        Mail::fake();

        $number = $this->number('CALADO', now()->subDays(15));
        User::factory()->create([
            'organization_id' => $number->organization_id,
            'role' => UserRole::Admin,
        ]);

        Tenancy::forget();

        $this->artisan('whatsapp:check-tokens', ['--no-mail' => true]);

        Mail::assertNothingQueued();
    }

    /**
     * Mail::fake() does not render the Blade: without this, an error in the view
     * would only surface when the worker actually tried to send.
     */
    public function test_the_silence_warning_renders(): void
    {
        $mail = new WhatsappNumberSilent('Acme', '+55 20 90000-1234', now()->subDays(15), 10);

        $this->assertStringContainsString('+55 20 90000-1234', $mail->render());
        $this->assertSame('Seu WhatsApp parou de receber mensagens', $mail->envelope()->subject);
    }

    private function account(string $wabaId, ?\DateTimeInterface $expiresAt): WhatsappAccount
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        return WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'waba_id' => $wabaId,
            'access_token' => 'token-do-cliente',
            'token_expires_at' => $expiresAt,
        ]);
    }

    private function lineOn(WhatsappAccount $account, User $owner, string $display): WhatsappNumber
    {
        return WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $account->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $owner->id,
            'phone_number_id' => 'PN-'.$owner->id,
            'display_phone_number' => $display,
            'last_event_at' => now(),
        ]);
    }

    private function number(string $phoneNumberId, ?\DateTimeInterface $lastEventAt): WhatsappNumber
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'waba_id' => 'WABA-'.$phoneNumberId,
            'access_token' => 'token-do-cliente',
        ]);

        return WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => $phoneNumberId,
            'display_phone_number' => $phoneNumberId,
            'last_event_at' => $lastEventAt,
        ]);
    }
}
