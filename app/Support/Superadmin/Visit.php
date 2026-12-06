<?php

namespace App\Support\Superadmin;

use App\Enums\SupportAction;
use App\Models\SuperadminAuditLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One support visit, assembled from its lines in the audit log.
 *
 * The log stores events, which is the right thing to store — each one is a fact
 * with a timestamp. But nobody reads a support record event by event: the
 * question is always "who was in there, when, and what did they touch", and
 * that is a visit.
 *
 * `endedAt` being null is a fact rather than missing data: it means the visit
 * was **never left**, so what ended it was the time-box. Worth seeing — an
 * agent who habitually closes the tab instead of leaving is leaving a live
 * session behind on a shared machine for up to half an hour.
 */
class Visit
{
    /**
     * @param  Collection<int, SuperadminAuditLog>  $events  in the order they happened
     */
    public function __construct(
        public readonly Collection $events,
    ) {}

    public function id(): string
    {
        return (string) $this->events->first()->visit_id;
    }

    public function actor(): string
    {
        return (string) $this->events->first()->actor_email;
    }

    public function organizationId(): ?int
    {
        return $this->events->first()->organization_id;
    }

    public function organizationName(): string
    {
        return (string) $this->events->first()->organization_name;
    }

    public function startedAt(): Carbon
    {
        return $this->events->first()->created_at;
    }

    /**
     * When the agent actually left, or null when they never did.
     */
    public function endedAt(): ?Carbon
    {
        return $this->events->firstWhere('action', SupportAction::Exit)?->created_at;
    }

    public function wasLeftOpen(): bool
    {
        return $this->endedAt() === null;
    }

    /**
     * Measured to the last thing that happened when nobody ever left, because
     * the alternative — measuring to the time-box — would report half an hour
     * of activity that did not happen.
     */
    public function minutes(): int
    {
        return (int) $this->startedAt()->diffInMinutes($this->endedAt() ?? $this->events->last()->created_at);
    }

    public function unlockedWrites(): bool
    {
        return $this->events->contains('action', SupportAction::AllowWrites);
    }

    public function changes(): int
    {
        return $this->events->where('action', SupportAction::Request)->count();
    }

    public function refusals(): int
    {
        return $this->events->where('action', SupportAction::Refused)->count();
    }

    /**
     * Entering and leaving are already said by the visit's own header, so the
     * body lists only what happened in between. A visit where nothing did shows
     * an empty body, which is the honest picture of somebody who only looked.
     *
     * @return Collection<int, SuperadminAuditLog>
     */
    public function steps(): Collection
    {
        return $this->events
            ->whereNotIn('action', [SupportAction::Enter, SupportAction::Exit])
            ->values();
    }
}
