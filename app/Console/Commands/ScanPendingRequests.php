<?php

namespace App\Console\Commands;

use App\Actions\Agenda\RecordPendingRequests;
use App\Jobs\DetectPendingRequests;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Every ten minutes: which conversations have gone quiet with the customer still
 * waiting?
 *
 * This is the half of the product a salesperson cannot do for themselves. A
 * customer asks for a revised proposal on Tuesday afternoon, gets "vou ver", and
 * by Thursday the thread has slid down the phone under forty others — no alarm
 * anywhere, because nothing failed. The dashboard's staleness read does not
 * catch it either: somebody *did* answer, so the conversation is not stale.
 *
 * The sweep itself is cheap and almost always finds nothing: the selection is
 * three SQL conditions (see {@see RecordPendingRequests::candidates()}), and a
 * model is only paid for once a real conversation has new inbound messages and
 * has stopped moving. What it produces lands on the agenda, and the agenda is
 * what `assistant:daily-digest` reads out at seven the next morning.
 *
 * Chosen over hanging this off the webhook, which would be event-driven and a
 * little faster: a sweep is self-healing. A webhook that never arrived, a job
 * that failed, a customer whose conversation predates the feature — all of them
 * are picked up by the next pass, and none of them would ever be picked up by a
 * dispatch that did not happen.
 */
class ScanPendingRequests extends Command
{
    protected $signature = 'assistant:scan-pending-requests
                            {--dry-run : List the candidates without queueing anything}
                            {--limit=200 : Most conversations to read in one pass, across all organizations}';

    protected $description = 'Reads settled conversations for customer requests nobody answered';

    public function handle(): int
    {
        $budget = max(1, (int) $this->option('limit'));
        $queued = 0;

        foreach ($this->organizations() as $organizationId) {
            if ($queued >= $budget) {
                break;
            }

            // Not optional: `set_config` is session-scoped and does not roll
            // back, so a tenant left standing is inherited by the next
            // organization in this loop — and it belongs to another company.
            $queued += Tenancy::runFor(
                $organizationId,
                fn () => $this->scan($organizationId, $budget - $queued),
            );
        }

        $this->info($this->option('dry-run')
            ? "Pedidos sem resposta: {$queued} conversa(s) seriam lidas."
            : "Pedidos sem resposta: {$queued} conversa(s) na fila.");

        // A budget spent to the last unit means there were probably more. Said
        // out loud because the alternative is a cap that silently truncates
        // every run and reads as "nothing else was pending".
        if ($queued >= $budget) {
            $this->warn("Limite de {$budget} atingido — o restante entra na próxima varredura.");
        }

        return self::SUCCESS;
    }

    /**
     * Every organization, read through `users`.
     *
     * `organizations` is under RLS and there is no tenant here, so it cannot be
     * queried directly — but `users` is deliberately outside RLS (README, "Why
     * `users` is left out"), which makes this cross-organization read need only
     * the named global scope removed and no `SECURITY DEFINER` function of its
     * own. Same argument, same shape, as `SendAssistantDigest`.
     *
     * Never `withoutGlobalScopes()`, which would also drop `SoftDeletingScope`
     * and resurrect the organizations of people who have left.
     *
     * @return Collection<int, int>
     */
    private function organizations(): Collection
    {
        return User::withoutGlobalScope('organization')
            ->whereNotNull('organization_id')
            ->distinct()
            ->orderBy('organization_id')
            ->pluck('organization_id');
    }

    /**
     * @return int how many conversations were queued for this organization
     */
    private function scan(int $organizationId, int $budget): int
    {
        $candidates = RecordPendingRequests::candidates()
            ->orderBy('id')
            ->limit($budget)
            ->get(['id', 'name']);

        foreach ($candidates as $customer) {
            if ($this->option('dry-run')) {
                $this->line("  [{$organizationId}] {$customer->name} (#{$customer->id})");

                continue;
            }

            DetectPendingRequests::dispatch($organizationId, $customer->id);
        }

        return $candidates->count();
    }
}
