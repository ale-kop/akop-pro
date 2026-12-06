<?php

namespace App\Console\Commands;

use App\Jobs\AnalyzeConversationHistory;
use App\Mail\ConversationSweepCeilingReached;
use App\Models\Customer;
use App\Support\Tenancy;
use App\Support\Usage\UnaskedReadBudget;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Starts the conversation reads nothing else will.
 *
 * `AnalyzeConversationHistory` decides whether a read is worth paying for when
 * a message arrives, so one or two messages followed by silence were never
 * read: the 24-hour allowance only meant anything if another message came.
 *
 * **It never goes through a row in flight.** `queueFor()` touches a pending row
 * to push its quiet window forward, and a sweep doing that every hour would
 * delay exactly the reads it exists to run. `dueForSweep()` refuses those first.
 *
 * **The ceiling is per organization and only stops this sweep.** One company's
 * long history cannot spend another's, and a read started by a real message
 * still runs after the ceiling: what is lost is the tail of a quiet
 * conversation, and the panel prints the date its summary reaches. Reaching it
 * is told to staff once per organization per month, since the sweep is
 * silent otherwise and the month could go by with nobody knowing.
 */
class SweepConversationReads extends Command
{
    protected $signature = 'assistant:sweep-conversation-reads
                            {--dry-run : List the candidates without queueing anything}
                            {--limit=20 : Most reads to start per organization in one run}';

    protected $description = 'Reads the quiet conversations no new message will trigger a read for';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $queued = 0;

        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            // A long closure: `fn ()` captures by value, and the count would
            // be added to a copy. See `RepriceUsageEvents`.
            Tenancy::runFor((int) $organization->id, function () use ($organization, $limit, &$queued) {
                $queued += $this->sweep((int) $organization->id, $limit);
            });
        }

        $this->info($this->option('dry-run')
            ? "Leituras de conversa: {$queued} seriam iniciadas."
            : "Leituras de conversa: {$queued} na fila.");

        return self::SUCCESS;
    }

    private function sweep(int $organizationId, int $limit): int
    {
        $spent = UnaskedReadBudget::spentThisMonth();
        $ceiling = UnaskedReadBudget::ceiling();

        if ($spent >= $ceiling) {
            Log::warning('Conversation read sweep skipped: the monthly ceiling was reached.', ['organization_id' => $organizationId]);

            if (! $this->option('dry-run')) {
                $this->tellStaff($organizationId, $spent, $ceiling);
            }

            return 0;
        }

        $queued = 0;

        foreach (AnalyzeConversationHistory::sweepCandidates()->lazyById() as $customer) {
            /** @var Customer $customer */
            if (! AnalyzeConversationHistory::dueForSweep($customer)) {
                continue;
            }

            if (! $this->option('dry-run')) {
                AnalyzeConversationHistory::queueFor($customer);
            }

            if (++$queued >= $limit) {
                break;
            }
        }

        return $queued;
    }

    /**
     * `add()` because it is atomic and the run repeats every hour: the first
     * one of the month is the only one that gets to send.
     */
    private function tellStaff(int $organizationId, int $spent, int $ceiling): void
    {
        $to = config('akop.ops_email');

        if (blank($to)) {
            Log::error('Conversation read sweep ceiling reached and akop.ops_email is empty.', ['organization_id' => $organizationId]);

            return;
        }

        if (! Cache::add("conversation-sweep:ceiling-told:{$organizationId}:".now()->format('Y-m'), true, now()->addDays(32))) {
            return;
        }

        Mail::to($to)->send(new ConversationSweepCeilingReached(
            organizationId: $organizationId,
            spent: number_format($spent / 1_000_000, 2, ',', '.'),
            ceiling: number_format($ceiling / 1_000_000, 2, ',', '.'),
            month: now()->format('m/Y'),
            environment: app()->environment(),
        ));
    }
}
