<?php

namespace App\Console\Commands;

use App\Mail\WeeklyDigest;
use App\Services\WeeklyDigestService;
use App\Support\Digest\ScanTallies;
use App\Support\Usage\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * The operations digest: one message a week with every figure AKOP Pro keeps.
 *
 * It is the deliberate exception to this application's "report by exception"
 * rule — the reasoning, including what that costs, is on `App\Mail\WeeklyDigest`.
 *
 * `--show` prints the same figures without sending, which is how the numbers get
 * checked against the screens they came from without waiting for Monday or
 * putting a test message in the shared inbox.
 */
class SendWeeklyDigest extends Command
{
    protected $signature = 'akop:weekly-digest
                            {--show : Print the figures instead of sending them}';

    protected $description = 'Sends the weekly operations digest to akop.ops_email';

    public function handle(WeeklyDigestService $digest): int
    {
        $to = config('akop.ops_email');

        // Same rule as `akop:phone-duplicates --mail`: a check that silently
        // cannot report is worse than no check, because an empty inbox is also
        // what a quiet week looks like.
        if (blank($to) && ! $this->option('show')) {
            $this->components->error('akop.ops_email is empty — nobody would be told. Set AKOP_OPS_EMAIL.');

            return self::FAILURE;
        }

        // The window is the seven days ending now, not "last calendar week":
        // whenever the schedule moves, the digest still covers exactly the time
        // since the previous one, with no gap and no overlap.
        $to_ = now();
        $from = $to_->copy()->subWeek();

        $figures = $digest->figures($from, $to_);

        if ($this->option('show')) {
            $this->table(['Figura', 'Valor'], [
                ['Janela', $figures->from->format('d/m H:i').' — '.$figures->to->format('d/m H:i')],
                ['AKOP paga', Money::each($figures->akopCost)],
                ['Organizações pagam', Money::each($figures->orgCost)],
                ['Eventos', $figures->events],
                ['Sem preço', $figures->unpriced],
                ['Organizações (total / ativas / novas)', "{$figures->organizations} / {$figures->activeOrganizations} / {$figures->newOrganizations}"],
                ['Visitas de suporte (com escrita)', "{$figures->supportVisits} ({$figures->supportVisitsWithWrites})"],
                ['Falhas (semana / acumulado)', "{$figures->failedJobsThisWeek} / {$figures->failedJobsTotal}"],
                ['Duplicatas (mesma / dividida / vendedores)', "{$figures->blockingDuplicates} / {$figures->splitDuplicates} / {$figures->sellerDuplicates}"],
                ['Precisa de atenção', $figures->needsAttention() ? 'sim' : 'não'],
            ]);

            $this->table(['Recurso de IA', 'Modelo configurado', 'Chamadas', 'Custo', 'Sem preço'], array_map(fn ($ai) => [
                $ai->feature->label(),
                $ai->model.($ai->effort ? " · {$ai->effort}" : ''),
                $ai->calls,
                Money::each(['USD' => $ai->costMicros]),
                $ai->unpriced,
            ], $figures->aiFeatures));

            $this->line("Varredura, {$figures->scanFrom?->format('d/m')} a {$figures->scanTo?->copy()->subDay()->format('d/m')}: {$figures->scanCalls} chamadas, {$figures->unreadScans()} sem leitura");
            $this->table(['Modelo · esforço', 'Leituras', 'Pendências', 'Promessas', 'Destaques'], array_map(fn ($t) => [
                $t->model.($t->effort ? " · {$t->effort}" : ''),
                $t->scans,
                ...array_map(fn ($list) => "{$t->kept[$list]} / {$t->proposed[$list]}", ScanTallies::LISTS),
            ], $figures->scanTallies));

            return self::SUCCESS;
        }

        Mail::to($to)->send(new WeeklyDigest($figures, app()->environment()));

        $this->components->info("Digest queued for {$to}.");

        return self::SUCCESS;
    }
}
