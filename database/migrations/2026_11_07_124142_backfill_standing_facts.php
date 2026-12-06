<?php

use App\Jobs\BackfillStandingFacts;
use App\Support\Tenancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Starts the one reading of every customer's history for what they want
     * and the limits they work under (see `BackfillStandingFacts`).
     *
     * A migration rather than a command, for the reason AGENTS.md gives ("A
     * one-shot that has to touch every tenant is a migration"). It writes
     * nothing and dispatches one job: the first step of a chain that reads one
     * window at a time and dispatches the next, so the queue never holds more
     * than one of them. The job leaves after this migration's transaction
     * commits.
     *
     * What it logs is the size of the work, counted inside each tenant with the
     * job's own scope; each customer's end is logged by the job.
     *
     * On a fresh database — tests, CI, `akop:setup` — there is nobody to read,
     * and the chain ends at its first step.
     */
    public function up(): void
    {
        $customers = 0;

        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            $customers += Tenancy::runFor((int) $organization->id, fn () => BackfillStandingFacts::candidates()->count());
        }

        Log::info('Standing facts backfill started.', ['customers' => $customers]);

        BackfillStandingFacts::next(0, 0);
    }
};
