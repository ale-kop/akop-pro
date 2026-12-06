<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Str;

/**
 * The only way `users.is_superadmin` is ever written.
 *
 * A command and not a screen, on purpose: a support role that can be granted
 * through the app is a support role that can be granted by whoever gets into
 * the app. This needs shell access to the server, which is a different set of
 * keys entirely — and it is the reason the column is absent from
 * `User::$fillable`, so that no `update()` anywhere can reach it by accident.
 *
 * It refuses an address outside `akop.superadmin_domains` rather than setting a
 * flag that `User::isSuperadmin()` would then ignore. A flag that is set and
 * does nothing is worse than a refusal: somebody walks away believing the
 * access exists.
 */
class ManageSuperadmin extends Command
{
    use ConfirmableTrait;

    protected $signature = 'akop:superadmin
                            {email : The account to grant it to}
                            {--revoke : Take it away instead}
                            {--force : Skip the confirmation in production}';

    protected $description = "Grants or revokes AKOP Pro's support role (superadmin)";

    public function handle(): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $email = Str::lower(trim($this->argument('email')));
        $revoking = $this->option('revoke');

        // No tenant in a console process, so the global scope adds nothing —
        // stated rather than relied upon, since the day somebody sets a tenant
        // in a command this would start silently finding nobody.
        $user = User::withoutGlobalScope('organization')->firstWhere('email', $email);

        if (! $user) {
            $this->error("Nenhuma conta com o e-mail {$email}.");

            return self::FAILURE;
        }

        if (! $revoking && ! $this->domainIsOurs($email)) {
            $this->error("O e-mail {$email} está fora dos domínios do superadmin.");
            $this->line('Configurados: '.implode(', ', config('akop.superadmin_domains')).' (SUPERADMIN_DOMAINS).');
            $this->line('A flag sozinha não daria acesso nenhum — por isso não vou gravá-la.');

            return self::FAILURE;
        }

        $user->forceFill(['is_superadmin' => ! $revoking])->save();

        $this->info($revoking
            ? "Acesso de superadmin removido de {$email}."
            : "{$email} agora é superadmin.");

        return self::SUCCESS;
    }

    private function domainIsOurs(string $email): bool
    {
        $domains = array_map(
            fn (string $domain) => '@'.ltrim(Str::lower($domain), '@'),
            config('akop.superadmin_domains', []),
        );

        return filled($domains) && Str::endsWith($email, $domains);
    }
}
