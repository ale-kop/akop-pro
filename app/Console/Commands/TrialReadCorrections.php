<?php

namespace App\Console\Commands;

use App\Support\Experiments\ReadCorrectionTrial;
use Illuminate\Console\Command;

/**
 * The measurement behind part B of README.md, "One section about the customer":
 * eleven designed cases through the read's real prompt and model, one call
 * each, nothing saved but the sheet and the usage rows. Never in production —
 * it runs inside the gate corpus's organization, which exists only where
 * `akop:narrative-corpus` wrote it.
 */
class TrialReadCorrections extends Command
{
    protected $signature = 'akop:trial-read-corrections
                            {label=run : A word for the run directory, such as "baseline" or "rule"}';

    protected $description = 'Runs the conversation read on designed correction cases and writes the sheet';

    public function handle(ReadCorrectionTrial $trial): int
    {
        if (app()->isProduction()) {
            $this->error('O teste de correção da leitura não roda em produção.');

            return self::FAILURE;
        }

        $result = $trial->run((string) $this->argument('label'));

        foreach ($result['results'] as $row) {
            $c = $row['checks'];
            $this->line(sprintf('%-3s corrigido=%s erro_ausente=%s mantidos=%s %s',
                $row['case']['id'], $c['must'] ? 'sim' : 'NÃO', $c['must_not'] ? 'sim' : 'NÃO', $c['keep'] ? 'sim' : 'NÃO', implode(', ', $c['lost'])));
        }

        $this->info("Rodada {$result['run']}: storage/app/private/{$result['path']}");

        return self::SUCCESS;
    }
}
