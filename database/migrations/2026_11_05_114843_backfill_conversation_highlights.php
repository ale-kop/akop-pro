<?php

use App\Jobs\BackfillConversationHighlights;
use App\Support\Tenancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * The one first reading of "Destaques" for customers the scan will not read
     * again until they write (see `BackfillConversationHighlights`).
     *
     * A migration rather than a command, for the reason AGENTS.md gives ("A
     * one-shot that has to touch every tenant is a migration"): it runs once,
     * and leaves nothing behind for somebody to run a second time. It writes
     * nothing itself — it dispatches jobs, which pay for the readings on the
     * queue, spaced apart so the assistant's replies are never stuck behind
     * them. The jobs leave after this migration's transaction commits.
     *
     * The candidates are chosen inside each tenant with the models' own scopes
     * (threads, soft deletes, written-off), never re-stated here by hand: this
     * file can never be edited once it has run.
     *
     * On a fresh database — tests, CI, `akop:setup` — there is nobody to read,
     * and it dispatches nothing.
     */
    public function up(): void
    {
        $dispatched = 0;
        $left = 0;

        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            Tenancy::runFor((int) $organization->id, function () use ($organization, &$dispatched, &$left) {
                foreach (BackfillConversationHighlights::candidates()->pluck('customers.id') as $customerId) {
                    if ($dispatched === BackfillConversationHighlights::CAP) {
                        $left++;

                        continue;
                    }

                    BackfillConversationHighlights::dispatch((int) $organization->id, (int) $customerId)
                        ->delay(now()->addSeconds($dispatched * BackfillConversationHighlights::SPACING_SECONDS));

                    $dispatched++;
                }
            });
        }

        Log::info('Highlights backfill dispatched.', ['dispatched' => $dispatched, 'left_out_past_the_cap' => $left]);
    }
};
