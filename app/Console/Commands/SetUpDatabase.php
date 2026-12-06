<?php

namespace App\Console\Commands;

use App\Actions\Organizations\CreateOrganization;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\TenantDatabase;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Str;

/**
 * From an empty database to one you can sign into, in a single command.
 *
 * The steps are not new — `migrate:fresh`, `db:seed`, `akop:superadmin` all
 * existed. What did not exist anywhere outside the test harness is the **order
 * and the two connections**, and getting either wrong fails in a way that does
 * not name its own cause:
 *
 * - `migrate:fresh` on the default connection dies at the first statement with
 *   "must be owner of table". The application user deliberately owns nothing —
 *   that is what makes RLS apply to it as it does in production.
 * - Dropping the tables drops the application user's privileges with them, so
 *   seeding right after a fresh migrate hits "permission denied" long before any
 *   policy is consulted. The GRANT has to be reissued in between, and it reads
 *   like an RLS bug when it is missing.
 *
 * Seeding runs on the **application** connection on purpose, not on the owner's.
 * The owner bypasses every policy, so a seeder run as owner would insert rows
 * that RLS then hides — the data would look right in psql and be invisible in
 * the app. Seeding as the application user is the same trip production takes.
 *
 * Destructive by definition, so it goes through `ConfirmableTrait` like the
 * framework's own: in production it asks first, and `--force` is the only way
 * past. `--account-only` is the exception that skips the destructive half
 * entirely — it is how you get a support login on a database you already have,
 * which `akop:superadmin` alone cannot do: that command grants the role to an
 * account and has never been able to create one.
 */
class SetUpDatabase extends Command
{
    use ConfirmableTrait;

    protected $signature = 'akop:setup
                            {--account-only : Leave the database alone and only create the support account}
                            {--no-seed : Skip the demo data}
                            {--no-superadmin : Skip creating the support account}
                            {--email= : E-mail for the support account, asked for when absent}
                            {--name= : Name for the support account}
                            {--force : Skip the confirmation in production}';

    protected $description = 'Rebuilds the database: fresh migrations, privileges, seed data and a superadmin';

    public function handle(): int
    {
        if ($this->option('account-only')) {
            return $this->createSupportAccount();
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->components->info('Recriando o banco de dados.');

        // As the owner, and inside the task so a failure shows against the step
        // that failed instead of scrolling past above it.
        $this->components->task('migrações', function () {
            // `migrate:fresh` leaves functions behind, and a stale one makes a
            // migration that changes its shape fail. See the method.
            TenantDatabase::dropRoutines();

            return $this->callSilently('migrate:fresh', [
                '--database' => TenantDatabase::OWNER_CONNECTION,
                '--force' => true,
            ]) === self::SUCCESS;
        });

        $this->components->task(
            'privilégios do usuário da aplicação',
            fn () => TenantDatabase::grantApplicationUserPrivileges(),
        );

        if (! $this->option('no-seed')) {
            $this->components->task(
                'dados de demonstração',
                fn () => $this->callSilently('db:seed', ['--force' => true]) === self::SUCCESS,
            );
        }

        if ($this->option('no-superadmin')) {
            $this->newLine();
            $this->components->info('Pronto. Nenhuma conta de suporte foi criada.');

            return self::SUCCESS;
        }

        return $this->createSupportAccount();
    }

    /**
     * The account, and then the role — through `akop:superadmin` rather than by
     * writing the flag here.
     *
     * `users.is_superadmin` having exactly one writer is the thing that makes it
     * safe to reason about: it is absent from `$fillable` so no `update()` can
     * reach it, and a second command doing its own `forceFill` would quietly
     * make that sentence untrue. Delegating also inherits the domain check for
     * free, so this cannot grant a role that `User::isSuperadmin()` would then
     * ignore.
     */
    private function createSupportAccount(): int
    {
        $this->newLine();
        $this->components->info('Conta de suporte (superadmin).');

        $email = Str::lower(trim($this->option('email') ?: $this->ask('E-mail')));

        $existing = User::withoutGlobalScope('organization')->firstWhere('email', $email);

        if ($existing) {
            $this->components->warn("Já existe uma conta com {$email} — vou apenas conceder o papel.");

            return $this->grantRole($email);
        }

        $name = $this->option('name') ?: $this->ask('Nome', 'Suporte AKOP');

        /*
         * Asked for, never taken as an option. A password on the command line
         * lands in the shell history and in the CI log, and this project's
         * oldest invariant is that a password is only ever set by the person it
         * belongs to — which here is whoever is at this keyboard. `secret()`
         * keeps it off the screen too.
         */
        $password = $this->secret('Senha (mínimo 8 caracteres)');

        if (strlen((string) $password) < 8) {
            $this->components->error('A senha precisa de pelo menos 8 caracteres. Nenhuma conta foi criada.');

            return self::FAILURE;
        }

        if ($password !== $this->secret('Confirme a senha')) {
            $this->components->error('As senhas não conferem. Nenhuma conta foi criada.');

            return self::FAILURE;
        }

        $this->components->task("conta {$email}", fn () => $this->makeUser($name, $email, $password));

        return $this->grantRole($email);
    }

    private function makeUser(string $name, string $email, string $password): void
    {
        try {
            // Sign-up's own shape: the organization is created first and entered
            // on the way (see CreateOrganization), because `users` is inserted
            // into a tenant that has to exist already.
            $organization = app(CreateOrganization::class)->handle($name);

            // Verified at creation: the address was typed at the server's own
            // prompt by the person it belongs to, and the support account
            // without recovery would be one forgotten password from support
            // having to restore support.
            User::forceCreate([
                'organization_id' => $organization->id,
                'role' => UserRole::Admin->value,
                'name' => $name,
                'email' => $email,
                'email_verified_at' => now(),
                'password' => $password,
            ]);
        } finally {
            // The command may go on to call another; none of them should
            // inherit the tenant this one entered.
            Tenancy::forget();
        }
    }

    /**
     * A failure here leaves a usable account without the support role, which is
     * a real outcome and not a half-finished one — so it says exactly that
     * instead of implying the whole run failed.
     */
    private function grantRole(string $email): int
    {
        $granted = $this->call('akop:superadmin', ['email' => $email, '--force' => true]);

        if ($granted !== self::SUCCESS) {
            $this->newLine();
            $this->components->warn("A conta {$email} existe e funciona, mas ficou sem o papel de suporte.");
            $this->components->warn('Ajuste SUPERADMIN_DOMAINS ou use um endereço de um domínio configurado.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->info("Pronto. Entre com {$email}.");

        return self::SUCCESS;
    }
}
