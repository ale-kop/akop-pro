<?php

namespace App\Services;

use App\Models\SuperadminAuditLog;
use App\Support\Superadmin\Visit;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Reads AKOP Pro's support record, one visit at a time.
 *
 * No SECURITY DEFINER function anywhere here, and that is the point rather than
 * an omission: `superadmin_audit_log` is deliberately outside RLS, because it
 * is our record and not the tenant's. Ordinary Eloquent reaches it from
 * anywhere, which is exactly what a log has to do — one the entered
 * organization could filter would disappear at the moment it mattered.
 *
 * **Visits are paginated, not events.** Paginating rows would cut a visit in
 * half across a page boundary, and half a visit is a worse answer than none:
 * the header says who and when, the body says what they touched, and split
 * apart neither half means anything.
 */
class SupportAuditService
{
    public function __construct(
        private readonly int $perPage = 20,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Visit>
     */
    public function visits(?int $organizationId = null): LengthAwarePaginator
    {
        $visits = SuperadminAuditLog::query()
            ->when($organizationId, fn ($query) => $query->where('organization_id', $organizationId))
            ->selectRaw('visit_id, max(created_at) as last_at')
            ->groupBy('visit_id')
            ->orderByDesc('last_at')
            ->paginate($this->perPage)
            ->withQueryString();

        $events = $this->eventsFor($visits->pluck('visit_id'));

        // `through()` keeps the paginator — and therefore the ordering the
        // query established — and only swaps what each item is.
        return $visits->through(fn (object $visit) => new Visit(
            $events->get($visit->visit_id, collect()),
        ));
    }

    /**
     * How many distinct people have entered how many organizations, over the
     * whole record. Cheap enough to be honest about: the log is written a
     * handful of times per visit, not per request.
     *
     * @return array{visits: int, agents: int, organizations: int}
     */
    public function summary(?int $organizationId = null): array
    {
        $query = SuperadminAuditLog::query()
            ->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId));

        return [
            'visits' => (clone $query)->distinct()->count('visit_id'),
            'agents' => (clone $query)->distinct()->count('actor_email'),
            'organizations' => (clone $query)->distinct()->count('organization_id'),
        ];
    }

    /**
     * Forgets every visit that ended before `$before`, and returns how many
     * visits went.
     *
     * **The unit is the visit, here as much as in `visits()`.** The cutoff is on
     * each visit's *last* event, never on each row's own `created_at`: a visit
     * that began before the window and ended inside it has to survive whole.
     * Cutting it at the boundary would drop its `enter` line, and `Visit` reads
     * the actor, the organization and the start time from `events->first()` — so
     * a half-purged visit does not read as incomplete, it reads as a *different*
     * visit, by whoever happened to act next. That is worse than either keeping
     * it or losing it.
     *
     * Deliberately no `Tenancy::useId()`, though this runs from the scheduler
     * with no request. The rule that a job must enter its tenant does not reach
     * here: `superadmin_audit_log` is outside RLS on purpose (see the model), so
     * there is no policy to satisfy and no organization this row belongs to.
     * Setting one would be wrong, not missing.
     */
    public function prune(CarbonInterface $before): int
    {
        $visitIds = SuperadminAuditLog::query()
            ->select('visit_id')
            ->groupBy('visit_id')
            ->havingRaw('max(created_at) < ?', [$before])
            ->pluck('visit_id');

        if ($visitIds->isEmpty()) {
            return 0;
        }

        // Chunked because `whereIn` with tens of thousands of uuids is a query
        // Postgres plans badly, not because the delete needs to be interruptible
        // — every row of a qualifying visit qualifies, so any prefix of this
        // loop leaves whole visits behind, never halves of them.
        $visitIds->chunk(500)->each(
            fn (Collection $chunk) => SuperadminAuditLog::query()->whereIn('visit_id', $chunk)->delete()
        );

        return $visitIds->count();
    }

    /**
     * @param  Collection<int, string>  $visitIds
     * @return Collection<string, Collection<int, SuperadminAuditLog>>
     */
    private function eventsFor(Collection $visitIds): Collection
    {
        if ($visitIds->isEmpty()) {
            return collect();
        }

        return SuperadminAuditLog::query()
            ->with('user:id,name')
            ->whereIn('visit_id', $visitIds)
            // `id` as the tiebreaker: several lines of one visit can share a
            // second — entering and being refused immediately, for instance —
            // and a visit whose first event is not `enter` would report the
            // wrong person and the wrong start.
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('visit_id');
    }
}
