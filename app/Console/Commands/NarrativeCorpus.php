<?php

namespace App\Console\Commands;

use App\Support\Experiments\NarrativeGateCorpus;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Writes the designed corpus of docs-and-specs/customer-ficha-phase-2.md,
 * gate B, in its two phases:
 *
 *     php artisan akop:narrative-corpus before   # history + a fresh read per customer
 *     php artisan queue:work --stop-when-empty   # the reads run
 *     php artisan akop:narrative-corpus after    # the recent messages, no reread
 *     php artisan akop:compare-narrative {seller} --customers=… --min-messages=25
 *
 * Never in production: the corpus is a measurement fixture, and the owner's
 * organization is not where it belongs (2026-11-12).
 */
class NarrativeCorpus extends Command
{
    protected $signature = 'akop:narrative-corpus
                            {phase : before (history + reads) or after (recent messages, no reread)}
                            {--force : Do not ask before spending}';

    protected $description = 'Seeds the designed sales corpus that measures the conversation read\'s narrative in the prompts (gate B)';

    public function handle(NarrativeGateCorpus $corpus): int
    {
        if (app()->isProduction()) {
            $this->error('O corpus do gate não roda em produção.');

            return self::FAILURE;
        }

        $phase = $this->argument('phase');

        if (! in_array($phase, ['before', 'after'], true)) {
            $this->error('Fase inválida: before ou after.');

            return self::FAILURE;
        }

        if ($phase === 'before') {
            if (! $this->option('force') && ! $this->confirm('15 clientes e 15 leituras do histórico na fila. Continuar?')) {
                return self::FAILURE;
            }

            $customers = $corpus->seedBefore();

            $this->info("Fase before: {$customers->count()} clientes, leituras na fila.");
            $this->line('Rode a fila (php artisan queue:work --stop-when-empty) e depois a fase after.');

            return self::SUCCESS;
        }

        try {
            $customers = $corpus->seedAfter();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $seller = $customers->first()->assigned_to;

        $this->info("Fase after: {$customers->count()} clientes com as mensagens recentes, sem releitura.");
        $this->line("php artisan akop:compare-narrative {$seller} --min-messages=25 --customers=".$customers->pluck('id')->implode(','));

        return self::SUCCESS;
    }
}
