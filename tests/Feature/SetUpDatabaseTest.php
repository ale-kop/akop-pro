<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Laravel\Prompts\Prompt;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `akop:setup` — the whole trip from an empty database to an account that can
 * sign in.
 *
 * These drive `--account-only`, and the destructive half is deliberately never
 * run from a test. It **cannot** be: the command migrates on the owner
 * connection while the test holds its own transaction open on the application
 * connection, so `drop table` waits on locks that only the test's own rollback
 * would release. It does not fail — it hangs until something kills it.
 *
 * That half needs no test of its own anyway. `RefreshesTenantDatabase` performs
 * exactly those two steps, in that order, through the same `TenantDatabase`
 * helper, before every test in the suite: a break there takes the whole suite
 * down rather than one assertion.
 *
 * What is left is what only exists in this command — that the account it creates
 * is a real, working one, and that the role stays delegated to
 * `akop:superadmin` rather than reimplemented.
 */
class SetUpDatabaseTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.superadmin_domains' => ['akop.pro']]);

        Tenancy::forget();
    }

    public function test_it_creates_an_account_that_can_actually_sign_in(): void
    {
        $this->artisan('akop:setup', ['--account-only' => true])
            ->expectsQuestion('E-mail', 'ana@akop.pro')
            ->expectsQuestion('Nome', 'Ana Suporte')
            ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-de-teste')
            ->expectsQuestion('Confirme a senha', 'senha-de-teste')
            ->assertSuccessful();

        $user = User::withoutGlobalScopes()->firstWhere('email', 'ana@akop.pro');

        $this->assertNotNull($user);
        $this->assertNotNull($user->organization_id, 'A user with no organization is invisible to every policy.');
        $this->assertTrue(Hash::check('senha-de-teste', $user->password));

        // Both halves of the role, not just the flag: a check reading only one
        // of them passes every test written against the other.
        $this->assertTrue($user->is_superadmin);
        $this->assertTrue($user->isSuperadmin());
    }

    /**
     * The password is asked for and never taken as an option — it would land in
     * the shell history and in the CI log. Anybody adding one has to delete this.
     */
    public function test_there_is_no_way_to_pass_a_password_on_the_command_line(): void
    {
        $definition = $this->app[Kernel::class]
            ->all()['akop:setup']
            ->getDefinition();

        $this->assertFalse($definition->hasOption('password'));
    }

    public function test_it_refuses_a_password_shorter_than_eight_characters(): void
    {
        $this->artisan('akop:setup', ['--account-only' => true])
            ->expectsQuestion('E-mail', 'ana@akop.pro')
            ->expectsQuestion('Nome', 'Ana Suporte')
            ->expectsQuestion('Senha (mínimo 8 caracteres)', 'curta')
            ->assertFailed();

        $this->assertNull(User::withoutGlobalScopes()->firstWhere('email', 'ana@akop.pro'));
    }

    public function test_it_refuses_when_the_confirmation_does_not_match(): void
    {
        $this->artisan('akop:setup', ['--account-only' => true])
            ->expectsQuestion('E-mail', 'ana@akop.pro')
            ->expectsQuestion('Nome', 'Ana Suporte')
            ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-de-teste')
            ->expectsQuestion('Confirme a senha', 'outra-senha-ai')
            ->assertFailed();

        $this->assertNull(User::withoutGlobalScopes()->firstWhere('email', 'ana@akop.pro'));
    }

    /**
     * The role comes from `akop:superadmin` and nowhere else, so the domain rule
     * applies here without being restated — a flag set on an address
     * `User::isSuperadmin()` ignores is worse than a refusal, because somebody
     * walks away believing the access exists.
     *
     * Reimplementing the grant with a `forceFill` in the command turns this red.
     */
    public function test_it_will_not_grant_the_role_to_an_address_outside_the_domains(): void
    {
        $this->artisan('akop:setup', ['--account-only' => true])
            ->expectsQuestion('E-mail', 'ana@example.com')
            ->expectsQuestion('Nome', 'Ana Suporte')
            ->expectsQuestion('Senha (mínimo 8 caracteres)', 'senha-de-teste')
            ->expectsQuestion('Confirme a senha', 'senha-de-teste')
            ->assertFailed();

        $user = User::withoutGlobalScopes()->firstWhere('email', 'ana@example.com');

        // The account is real and usable — it just has no support role. Saying
        // so is the honest report; deleting it would be worse.
        $this->assertNotNull($user);
        $this->assertFalse($user->is_superadmin);
    }

    /**
     * Running it against a database that already has the account must not fail
     * on the unique index — the commonest second run there is.
     */
    public function test_an_existing_account_is_granted_the_role_rather_than_recreated(): void
    {
        $existing = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'ana@akop.pro',
        ]);

        Tenancy::forget();

        $this->artisan('akop:setup', ['--account-only' => true])
            ->expectsQuestion('E-mail', 'ana@akop.pro')
            ->assertSuccessful();

        $this->assertSame(1, User::withoutGlobalScopes()->where('email', 'ana@akop.pro')->count());
        $this->assertTrue($existing->fresh()->is_superadmin);
    }

    /**
     * It drops every table, so it belongs to the same family as `migrate:fresh`
     * — in production it asks before doing anything, and `--force` is the only
     * way past.
     */
    public function test_it_refuses_to_run_unattended_in_production(): void
    {
        $this->app['env'] = 'production';

        // Outside `testing` the command no longer routes Prompts through the
        // console's question helper, and with no TTY `confirm()` returns its
        // default without asking. The framework flushes Prompts between tests,
        // so this cannot ride on a fallback an earlier test left switched on.
        Prompt::fallbackWhen(true);

        User::factory()->create(['organization_id' => Organization::factory()->create()]);
        Tenancy::forget();

        $this->artisan('akop:setup', ['--no-seed' => true, '--no-superadmin' => true])
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        // Nothing was dropped.
        $this->assertSame(1, User::withoutGlobalScopes()->count());
    }
}
