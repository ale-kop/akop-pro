<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Support\WithoutTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Retired on 2026-11-07, with the standing facts it read for
 * (docs-and-specs/customer-ficha.md, "The audit"): it walked every customer's
 * history for "O que quer" and "Alçada / restrição", and of the 40 it wrote on
 * the test lines 4 were right.
 *
 * It stays, doing nothing, because the migration `backfill_standing_facts`
 * names it — that migration ran in production and is never edited, and every
 * fresh database (tests, CI, `akop:setup`) runs it. The chain it used to be,
 * one window a step with the position in the payload, is in git history
 * before this commit, if a backfill like it is ever needed again.
 */
class BackfillStandingFacts implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $organizationId = 0,
        public readonly int $customerId = 0,
        public readonly ?string $after = null,
        public readonly int $calls = 0,
        public readonly int $written = 0,
    ) {}

    /**
     * Nobody: there is nothing left to read for.
     *
     * @return Builder<Customer>
     */
    public static function candidates(): Builder
    {
        return Customer::query()->whereRaw('false');
    }

    /** Starts nothing. */
    public static function next(int $organizationId, int $afterCustomerId, int $delaySeconds = 0): void {}

    #[WithoutTenant('Retired: it reads and writes nothing; a step still on a queue from before simply ends.')]
    public function handle(): void {}
}
