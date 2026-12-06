<?php

namespace App\Services;

use App\Enums\SupportAction;
use App\Enums\UsageFeature;
use App\Enums\UsageKind;
use App\Models\SuperadminAuditLog;
use App\Support\Digest\AiFeatureWeek;
use App\Support\Digest\ScanTallies;
use App\Support\Digest\WeeklyFigures;
use App\Support\PhoneDuplicates;
use App\Support\Usage\AiPricing;
use App\Support\Usage\Money;
use App\Support\Usage\OrganizationUsage;
use App\Support\Usage\WhatsAppPricing;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Gathers one week of figures for the operations digest.
 *
 * **Every cross-tenant read here goes through something that already exists.**
 * Usage and the organization directory come from `SupportConsoleService`, which
 * reads the two `SECURITY DEFINER` functions built for exactly this; the phone
 * checks come from `PhoneDuplicates`, on the owner connection. Nothing in this
 * class opens a new way past a policy, and nothing queries a tenant table
 * directly — a report is the most tempting place to do that and the worst place
 * to have done it, because it runs unattended and nobody reads the SQL again.
 *
 * `superadmin_audit_log`, `scan_tallies` and `failed_jobs` are read as ordinary
 * tables because all three are outside RLS by design: they are AKOP Pro's own
 * records, not any organization's.
 *
 * No `Tenancy::useId()`, though this runs from the scheduler with no request.
 * The rule that background work must enter its tenant does not apply to a report
 * that is *about* every tenant: there is no organization this belongs to, and
 * setting one would silently reduce the digest to a single customer.
 */
class WeeklyDigestService
{
    public function __construct(
        private readonly SupportConsoleService $console,
        private readonly PhoneDuplicates $duplicates,
        private readonly ScanTallies $tallies,
    ) {}

    public function figures(CarbonInterface $from, CarbonInterface $to): WeeklyFigures
    {
        $organizations = $this->console->organizations($from, $to);

        // Whole days, Monday to Sunday for a Monday digest: a per-day row
        // cannot answer "since 07:00 last Monday", and pretending it could
        // would compare two different windows in one section.
        $scanFrom = $this->startOfDay($from);
        $scanTo = $this->startOfDay($to);

        return new WeeklyFigures(
            from: Carbon::instance($from->toDateTime()),
            to: Carbon::instance($to->toDateTime()),

            // Summed down each column and never across the two. Which column a
            // cost lands in is whose money it is — see `WeeklyFigures`.
            akopCost: Money::sumByCurrency($organizations->map(fn (OrganizationUsage $o) => $o->akopCost)),
            orgCost: Money::sumByCurrency($organizations->map(fn (OrganizationUsage $o) => $o->orgCost)),
            events: (int) $organizations->sum(fn (OrganizationUsage $o) => $o->events()),

            // Unpriced is not free: it is a model absent from the price table,
            // so a rising number here means the digest's own money figures are
            // under-reporting and the table needs a look.
            unpriced: (int) $organizations->sum(
                fn (OrganizationUsage $o) => $o->akopUnpriced + $o->orgUnpriced
            ),

            organizations: $organizations->count(),
            activeOrganizations: $organizations->filter(fn (OrganizationUsage $o) => $o->events() > 0)->count(),
            newOrganizations: $organizations->filter(
                fn (OrganizationUsage $o) => $o->createdAt->gte($from)
            )->count(),

            supportVisits: $this->visits($from, $to),
            supportVisitsWithWrites: $this->visits($from, $to, SupportAction::AllowWrites),

            failedJobsThisWeek: $this->failedJobs($from),
            failedJobsTotal: $this->failedJobs(null),

            blockingDuplicates: count($this->duplicates->blocking()),
            splitDuplicates: count($this->duplicates->split()),
            sellerDuplicates: count($this->duplicates->sellers()),

            // Not a figure about the week — a fact about the price table, and
            // the digest is the only thing that reaches a person on a schedule
            // before 2026-10-01 rather than after it.
            serviceRepricingDays: WhatsAppPricing::serviceRepricingDays(),

            aiFeatures: $this->aiFeatures($from, $to),

            scanTallies: $this->tallies->between($scanFrom, $scanTo)->all(),
            scanFrom: $scanFrom,
            scanTo: $scanTo,
            scanCalls: $this->calls(UsageFeature::PendingRequest, $scanFrom, $scanTo),
            scanModel: config('services.pending_request.model'),
            scanEffort: config('services.pending_request.effort'),
        );
    }

    /**
     * Every AI feature, including the ones that made no call this week: a row
     * at zero is the answer to "is this still running", and an absent row
     * would read as a feature that no longer exists.
     *
     * @return list<AiFeatureWeek>
     */
    private function aiFeatures(CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = $this->console->featuresAcrossOrganizations($from, $to)->groupBy('feature');

        return collect(UsageFeature::cases())
            ->filter(fn (UsageFeature $feature) => $feature->kind() === UsageKind::AiCall)
            ->map(function (UsageFeature $feature) use ($rows) {
                $mine = $rows->get($feature->value, collect());
                $key = $feature->serviceConfigKey();

                return new AiFeatureWeek(
                    feature: $feature,
                    model: config("services.{$key}.model"),
                    effort: config("services.{$key}.effort"),
                    calls: (int) $mine->sum('events'),
                    // AI is billed in dollars only; a row in any other
                    // currency would be a bug elsewhere, and adding it here
                    // would hide it inside a dollar figure.
                    costMicros: (int) $mine->where('currency', AiPricing::CURRENCY)->sum('cost_micros'),
                    unpriced: (int) $mine->sum('unpriced'),
                );
            })
            ->values()
            ->all();
    }

    private function calls(UsageFeature $feature, CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) $this->console->featuresAcrossOrganizations($from, $to)
            ->where('feature', $feature->value)
            ->sum('events');
    }

    private function startOfDay(CarbonInterface $moment): Carbon
    {
        return Carbon::instance($moment->toDateTime())->startOfDay();
    }

    /**
     * Counted by `visit_id` and not by row: a visit is one act of support, and
     * counting its events instead would report a thorough visit as several.
     */
    private function visits(CarbonInterface $from, CarbonInterface $to, ?SupportAction $action = null): int
    {
        return SuperadminAuditLog::query()
            ->whereBetween('created_at', [$from, $to])
            ->when($action, fn ($q) => $q->where('action', $action))
            ->distinct()
            ->count('visit_id');
    }

    /**
     * `failed_jobs` is framework-owned and outside RLS, so it is read straight.
     * Two numbers rather than one: what broke this week is the news, and what is
     * still sitting there is whether anybody dealt with it.
     */
    private function failedJobs(?CarbonInterface $since): int
    {
        return DB::connection(config('queue.failed.database'))
            ->table(config('queue.failed.table'))
            ->when($since, fn ($q) => $q->where('failed_at', '>=', $since))
            ->count();
    }
}
