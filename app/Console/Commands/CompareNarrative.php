<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Experiments\NarrativeComparison;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/**
 * Step 2 of docs-and-specs/customer-ficha-phase-2.md: the blind comparison
 * that decides whether the conversation read's narrative enters the prompts
 * (`akop.ai.narrative_in_prompts`).
 *
 * It spends real model calls — two recommendations per customer, metered with
 * the run in `usage_events.experiment` — and writes the blind sheet and the
 * key under `storage/app/private/experiments/narrative/`. The salesperson is
 * named on the command line; the restriction that matters is the dossier's,
 * which reads only that seller's line.
 */
class CompareNarrative extends Command
{
    protected $signature = 'akop:compare-narrative
                            {user : The salesperson whose own customers are compared}
                            {--customers= : Customer ids, comma-separated, when the default set is not the sales corpus}
                            {--min-messages=40 : Only customers with at least this many messages on the seller\'s line}
                            {--limit=15 : How many customers}
                            {--force : Do not ask before spending}';

    protected $description = 'Asks the recommendation with and without the conversation read\'s narrative, blind, on one salesperson\'s customers';

    public function handle(NarrativeComparison $comparison): int
    {
        if ($pruned = $comparison->prune()) {
            $this->line("Removidas {$pruned} rodadas com mais de ".NarrativeComparison::RETENTION_DAYS.' dias.');
        }

        $user = User::withoutGlobalScope('organization')->find($this->argument('user'));

        if (! $user?->organization_id) {
            $this->error('Vendedor não encontrado.');

            return self::FAILURE;
        }

        return Tenancy::runFor($user->organization_id, fn () => $this->compare($comparison, $user));
    }

    private function compare(NarrativeComparison $comparison, User $user): int
    {
        $only = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('customers')))));

        $customers = $comparison->corpus($user, max(1, (int) $this->option('min-messages')), max(1, (int) $this->option('limit')), $only);

        if ($customers->isEmpty()) {
            $this->warn('Nenhum cliente elegível: só entram clientes com leitura concluída e histórico acima do mínimo.');

            return self::FAILURE;
        }

        $calls = $customers->count() * 2;

        if (! $this->option('force') && ! $this->confirm("{$customers->count()} clientes, {$calls} chamadas ao modelo. Continuar?")) {
            return self::FAILURE;
        }

        $result = $comparison->run($user, $customers);

        $this->info("Rodada {$result['run']}: {$result['compared']} clientes comparados.");
        // The `local` disk's root; the test holds that the file is really there.
        $this->line('Pontue storage/app/private/'.$comparison->path($result['run'], 'sheet.md').' sem abrir key.json. A barra está na spec, step 2.');

        return self::SUCCESS;
    }
}
