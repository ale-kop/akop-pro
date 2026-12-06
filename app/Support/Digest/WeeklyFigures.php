<?php

namespace App\Support\Digest;

use App\Support\Usage\WhatsAppPricing;
use Illuminate\Support\Carbon;

/**
 * One week of AKOP Pro, as numbers.
 *
 * **It has no `total()` on the money, for the same reason `OrganizationUsage`
 * has none.** `akopCost` is what AKOP owes the model providers and Meta
 * for what the assistant sent; `orgCost` is what its customers owe Meta
 * for traffic through their own WABAs. A single figure mixing them is nobody's
 * invoice, and a digest is exactly the place where somebody would be tempted to
 * print one because it fits the layout.
 *
 * `blockingDuplicates` and `splitDuplicates` are kept apart for the same kind of
 * reason: one means a unique index would refuse to build, the other means the
 * index is fine and two records need merging. Summing them answers neither
 * question.
 */
class WeeklyFigures
{
    public function __construct(
        public readonly Carbon $from,
        public readonly Carbon $to,
        /** @var array<string, int> micros keyed by currency */
        public readonly array $akopCost,
        /** @var array<string, int> micros keyed by currency */
        public readonly array $orgCost,
        public readonly int $events,
        public readonly int $unpriced,
        public readonly int $organizations,
        public readonly int $activeOrganizations,
        public readonly int $newOrganizations,
        public readonly int $supportVisits,
        public readonly int $supportVisitsWithWrites,
        public readonly int $failedJobsThisWeek,
        public readonly int $failedJobsTotal,
        public readonly int $blockingDuplicates,
        public readonly int $splitDuplicates,
        public readonly int $sellerDuplicates,
        /**
         * Days until Meta starts charging for a free-form reply — negative once
         * it already does, null once the price table has been updated and there
         * is nothing left to say. {@see WhatsAppPricing::serviceRepricingDays()}
         */
        public readonly ?int $serviceRepricingDays = null,
        /** @var list<AiFeatureWeek> one per AI feature, calls or not */
        public readonly array $aiFeatures = [],
        /** @var list<ScanTally> one per model and effort the scan ran on */
        public readonly array $scanTallies = [],
        /** The whole days the tallies cover, `[from, to)`. */
        public readonly ?Carbon $scanFrom = null,
        public readonly ?Carbon $scanTo = null,
        /** The scan's model calls over the same days, from `usage_events`. */
        public readonly int $scanCalls = 0,
        public readonly ?string $scanModel = null,
        public readonly ?string $scanEffort = null,
    ) {}

    /**
     * The tally for the setting the scan runs on now — the one a threshold may
     * judge. A setting the owner already moved away from is history: printed,
     * never a reason to mark the week.
     */
    public function currentScan(): ?ScanTally
    {
        foreach ($this->scanTallies as $tally) {
            if ($tally->isConfigured($this->scanModel, $this->scanEffort)) {
                return $tally;
            }
        }

        return null;
    }

    /**
     * Model calls whose answer never reached PHP's checks: a refusal or a reply
     * that was not the JSON asked for. `decode()` throws before the tally is
     * written, so the gap between the meter and the tallies is exactly those.
     */
    public function unreadScans(): int
    {
        $tallied = array_sum(array_map(fn (ScanTally $t) => $t->scans, $this->scanTallies));

        return max(0, $this->scanCalls - $tallied);
    }

    /**
     * Whether the service price is now wrong rather than merely about to be.
     *
     * Before the date, a zero is correct and the digest only mentions it. After
     * it, every free-form reply is being metered at nothing — which does not
     * look like a bug, it looks like a cheap month, and that is exactly the
     * shape of error nobody catches by reading a report.
     */
    public function serviceIsUnderMetered(): bool
    {
        return $this->serviceRepricingDays !== null && $this->serviceRepricingDays <= 0;
    }

    /**
     * Whether anything in here is worth acting on.
     *
     * The digest is sent either way — that is what makes it a digest rather than
     * the exception reports the rest of this application uses. What this decides
     * is only whether the message says so at the top, so a week that needs
     * attention does not read identically to a quiet one at a glance.
     */
    public function needsAttention(): bool
    {
        return $this->failedJobsThisWeek > 0
            || $this->serviceIsUnderMetered()
            || $this->blockingDuplicates > 0
            || $this->splitDuplicates > 0
            || $this->sellerDuplicates > 0
            || $this->unpriced > 0
            || $this->currentScan()?->losesQuotes() === true;
    }
}
