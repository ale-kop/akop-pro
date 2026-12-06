<?php

namespace App\Console\Commands;

use App\Jobs\AnalyzeConversationHistory;
use App\Models\Customer;
use App\Support\Tenancy;
use App\Support\Usage\UnaskedReadBudget;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads from scratch every customer that moved and was not read from scratch
 * in the last week, so a wrong sentence in the rolling read lives a week at
 * most (README.md, "One section about the customer").
 *
 * The rolling read takes its previous summary as ground truth, so whatever it
 * once got wrong — another line's facts, history that arrived late, a
 * misreading — is restated on every later read until somebody presses
 * "Reler do zero". This is that button, pressed for whoever is due.
 *
 * **Daily, not weekly**, though each customer comes up about once a week:
 * the cutoff is a day short of the period, so the guarantee survives the
 * seconds between the schedule and the rows it writes, and a failed rebuild
 * is tried again the next day rather than the next week
 * (`AnalyzeConversationHistory::rebuildCandidates()`).
 *
 * **Same budget as the hourly sweep**, per organization (`UnaskedReadBudget`):
 * past it, this starts nothing, and a rebuild already queued stops at its
 * next job. The sweep is the one that tells staff, once a month; this only
 * logs, since the same month's ceiling would be reported twice. A customer
 * with a read in flight is left for the next day.
 */
class RebuildConversationReads extends Command
{
    protected $signature = 'assistant:rebuild-conversation-reads
                            {--dry-run : List how many would be rebuilt without queueing anything}
                            {--limit=500 : Most rebuilds to start per organization in one run}';

    protected $description = 'Rereads from scratch the conversations that moved since their last rebuild';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $queued = 0;

        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            // A long closure: `fn ()` captures by value, and the count would
            // be added to a copy. See `RepriceUsageEvents`.
            Tenancy::runFor((int) $organization->id, function () use ($organization, $limit, &$queued) {
                $queued += $this->rebuild((int) $organization->id, $limit);
            });
        }

        $this->info($this->option('dry-run')
            ? "Releituras do zero: {$queued} seriam iniciadas."
            : "Releituras do zero: {$queued} na fila.");

        return self::SUCCESS;
    }

    private function rebuild(int $organizationId, int $limit): int
    {
        if (UnaskedReadBudget::reached()) {
            Log::warning('Conversation read rebuild skipped: the monthly ceiling was reached.', ['organization_id' => $organizationId]);

            return 0;
        }

        $queued = 0;

        foreach (AnalyzeConversationHistory::rebuildCandidates()->lazyById() as $customer) {
            /** @var Customer $customer */
            if ($this->option('dry-run')) {
                $queued += ($customer->isColleagueThread() || AnalyzeConversationHistory::readInFlight($customer)) ? 0 : 1;
            } elseif (AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true)) {
                $queued++;
            }

            if ($queued >= $limit) {
                break;
            }
        }

        return $queued;
    }
}
