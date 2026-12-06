<?php

namespace App\Services;

use App\Enums\UsageFeature;
use App\Enums\UsagePayer;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\Usage\OrganizationUsage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the support console knows, assembled in PHP.
 *
 * The database's part is two SECURITY DEFINER functions that do the one thing
 * RLS makes impossible from here — read across tenants — and the one thing SQL
 * is genuinely better at: turning however many million `usage_events` rows into
 * a few dozen grouped ones. Everything after that is here, where it can be read
 * next to the screen it feeds, typed, and changed without a migration.
 *
 * The members list is the clearest illustration of where the line sits: it
 * needs no function at all, because `users` is deliberately outside RLS (the
 * README explains why) and ordinary Eloquent reaches it. A door is opened only
 * where a policy actually closes something.
 *
 * The month is a **naive wall-clock range**, matching how `occurred_at` was
 * written. Every timestamp column in this app is `timestamp without time zone`
 * and `config('app.timezone')` is America/São Paulo, so "August" here means the
 * August a Brazilian would recognise on a calendar, with no conversion at
 * either end.
 */
class SupportConsoleService
{
    /**
     * Every organization, ordered by what it costs AKOP Pro — including the
     * ones that consumed nothing.
     *
     * An organization with no usage this month is a row and not an absence: a
     * customer who stopped using the product is the single most useful thing
     * this screen can show, and reading them as missing would hide it. That is
     * why the directory is the outer loop and the totals are looked up against
     * it, rather than the other way round.
     *
     * @return Collection<int, OrganizationUsage>
     */
    public function organizations(CarbonInterface $from, CarbonInterface $to): Collection
    {
        $totals = $this->totals($from, $to)->groupBy('organization_id');
        $people = $this->people();

        return collect(DB::select('SELECT * FROM akop_organizations()'))
            ->map(fn (object $organization) => $this->line(
                $organization,
                $totals->get($organization->id, collect()),
                $people->get($organization->id, collect())->all(),
            ))
            // Dollars first, then reais, as a tie-break and not as a sum: the
            // order is approximate across currencies and says so by not
            // pretending to convert. A model-heavy organization sorts above a
            // message-heavy one because AI is where AKOP's spend is.
            ->sortByDesc(fn (OrganizationUsage $usage) => [
                $usage->akopCost['USD'] ?? 0,
                $usage->akopCost['BRL'] ?? 0,
            ])
            ->values();
    }

    public function organization(int $organizationId, CarbonInterface $from, CarbonInterface $to): ?OrganizationUsage
    {
        return $this->organizations($from, $to)->firstWhere('id', $organizationId);
    }

    /**
     * One organization broken down by what produced the spend, already grouped
     * by who pays — the console never shows the two mixed, so it never has to
     * remember not to.
     *
     * @return Collection<string, Collection<int, object>> keyed by UsagePayer value
     */
    public function features(int $organizationId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->totals($from, $to)
            ->where('organization_id', $organizationId)
            ->each(function (object $row) {
                // The enums carry the pt-BR wording, and resolving it here
                // keeps the Blade to presentation. `tryFrom` because a row
                // written by an older deploy may name a feature this code no
                // longer has — history is not rewritten to match the enum.
                $row->label = UsageFeature::tryFrom($row->feature)?->label() ?? $row->feature;
            })
            ->sortBy([['currency', 'desc'], ['cost_micros', 'desc']])
            ->groupBy(fn (object $row) => $row->payer)
            ->sortBy(fn (Collection $rows, string $payer) => $payer === UsagePayer::Akop->value ? 0 : 1);
    }

    /**
     * Every organization's rows summed per feature, payer and currency.
     *
     * For a report about the platform rather than about one customer — the
     * weekly digest's per-feature table. Same function, same rows; only the
     * grouping that drops `organization_id` happens here, in PHP.
     *
     * @return Collection<int, object{feature: string, payer: string, currency: string, events: int, cost_micros: int, unpriced: int}>
     */
    public function featuresAcrossOrganizations(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->totals($from, $to)
            ->groupBy(fn (object $row) => "{$row->feature}|{$row->payer}|{$row->currency}")
            ->map(fn (Collection $rows) => (object) [
                'feature' => $rows->first()->feature,
                'payer' => $rows->first()->payer,
                'currency' => $rows->first()->currency,
                'events' => (int) $rows->sum('events'),
                'cost_micros' => (int) $rows->sum('cost_micros'),
                'unpriced' => (int) $rows->sum('unpriced'),
            ])
            ->values();
    }

    /**
     * The grouped fact table, read once per request and reused.
     *
     * Every organization's rows come back rather than only the one a detail
     * page asked for. At a couple of dozen rows per organization per month that
     * is nothing, and the alternative — a parameter on the function — puts a
     * decision about *which* screen is asking back into the database.
     *
     * @return Collection<int, object>
     */
    private function totals(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return collect(DB::select(
            'SELECT * FROM akop_usage_totals(?, ?)',
            [$this->stamp($from), $this->stamp($to)],
        ));
    }

    /**
     * Who is in each organization, administrators first.
     *
     * No SECURITY DEFINER function, and no `set_config` either: `users` is the
     * one tenant table deliberately left outside RLS, so dropping the
     * organization scope is genuinely enough here. Anywhere else in the app it
     * would not be, and that difference is worth noticing rather than copying.
     *
     * The scope is dropped by name and SoftDeletes stays on: a member removed
     * from the team is not somebody inside the organization.
     *
     * @return Collection<int, Collection<int, object{name: string, role: string}>>
     */
    private function people(): Collection
    {
        return User::withoutGlobalScope('organization')
            ->orderBy('name')
            ->get(['organization_id', 'name', 'role'])
            // Stable, so the alphabetical order survives inside each group.
            ->sortBy(fn (User $user) => $user->role === UserRole::Admin ? 0 : 1)
            ->groupBy('organization_id')
            ->map(fn (Collection $members) => $members
                ->map(fn (User $user) => (object) [
                    'name' => (string) $user->name,
                    'role' => $user->role?->label() ?? '',
                ])
                ->values());
    }

    /**
     * @param  Collection<int, object>  $rows  this organization's grouped totals
     * @param  list<object{name: string, role: string}>  $people
     */
    private function line(object $organization, Collection $rows, array $people): OrganizationUsage
    {
        $akop = $rows->where('payer', UsagePayer::Akop->value);
        $organizationRows = $rows->where('payer', UsagePayer::Organization->value);

        return new OrganizationUsage(
            id: (int) $organization->id,
            name: $organization->name,
            // Blank and missing are the same answer: nothing to show.
            description: filled($organization->business_description) ? trim($organization->business_description) : null,
            createdAt: Carbon::parse($organization->created_at),
            people: $people,
            // `sum()` over a set of nullable costs skips the nulls, which is
            // exactly right: an unpriced event is not a free one, and the count
            // beside it is what says the total is incomplete.
            akopCost: $this->byCurrency($akop),
            akopEvents: (int) $akop->sum('events'),
            akopUnpriced: (int) $akop->sum('unpriced'),
            orgCost: $this->byCurrency($organizationRows),
            orgEvents: (int) $organizationRows->sum('events'),
            orgUnpriced: (int) $organizationRows->sum('unpriced'),
        );
    }

    /**
     * Each currency summed on its own. A group whose events were all unpriced
     * comes out as zero in that currency, and the `unpriced` count beside it is
     * what says the zero is incomplete.
     *
     * @param  Collection<int, object>  $rows
     * @return array<string, int>
     */
    private function byCurrency(Collection $rows): array
    {
        return $rows
            ->groupBy('currency')
            ->map(fn (Collection $group) => (int) $group->sum('cost_micros'))
            ->all();
    }

    /**
     * The format the naive `timestamp` columns are compared in.
     */
    private function stamp(CarbonInterface $moment): string
    {
        return $moment->format('Y-m-d H:i:s');
    }
}
