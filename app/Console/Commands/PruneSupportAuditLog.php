<?php

namespace App\Console\Commands;

use App\Services\SupportAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Gives `superadmin_audit_log` an end.
 *
 * The table is append-only and nothing ever removed from it, so it grew for as
 * long as AKOP Pro had customers. Slowly — a handful of lines per visit and one
 * per write, never per request — which is exactly why it needed deciding on
 * purpose rather than when it started to hurt.
 *
 * **Not `Prunable` / `model:prune`.** That trait deletes in chunks keyed by the
 * primary key, and the criterion here is not a property of a row: a line is kept
 * or forgotten according to when the *visit* it belongs to ended. The floor
 * guard below has nowhere to live in that flow either, and `model:prune` would
 * report rows where the only number worth reading is visits.
 */
class PruneSupportAuditLog extends Command
{
    protected $signature = 'superadmin:prune-audit-log
                            {--months= : Retention window, overriding config akop.audit_retention_months}
                            {--pretend : Report what would be forgotten, without deleting}';

    protected $description = 'Forgets support visits older than the configured retention window';

    public function handle(SupportAuditService $audit): int
    {
        $months = (int) ($this->option('months') ?: config('akop.audit_retention_months'));
        $floor = (int) config('akop.audit_retention_floor_months');

        /*
         * The one thing this command must not do is obey a mistake. Every other
         * failure here is loud — a bad connection throws, a bad query throws —
         * but a retention of 2 where 24 was meant succeeds, reports a large
         * number cheerfully, and leaves a record that reads like a quiet two
         * months. There is nothing to notice afterwards and nothing to restore.
         */
        if ($months < $floor) {
            $this->error("Retenção de {$months} meses está abaixo do piso de {$floor}. Nada foi apagado.");

            return self::FAILURE;
        }

        $before = now()->subMonths($months)->startOfDay();

        if ($this->option('pretend')) {
            $this->line("Visitas encerradas antes de {$before->format('d/m/Y')} seriam apagadas.");

            return self::SUCCESS;
        }

        $forgotten = $audit->prune($before);

        // To the log and not only to stdout: the rows themselves are gone, so
        // this line is the only remaining evidence that they were removed by
        // policy rather than by somebody with a psql prompt.
        Log::info('Support audit log pruned', [
            'visits' => $forgotten,
            'before' => $before->toDateTimeString(),
            'retention_months' => $months,
        ]);

        $this->info("{$forgotten} ".($forgotten === 1 ? 'visita apagada' : 'visitas apagadas')." (anteriores a {$before->format('d/m/Y')}).");

        return self::SUCCESS;
    }
}
