<?php

namespace App\Services;

use App\Enums\AgendaEntryKind;
use App\Enums\CalendarScope;
use App\Models\AgendaEntry;
use App\Models\User;
use App\Support\Week;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Dated commitments as seven days: tasks, events and customer promises.
 *
 * Conversation history belongs on the customer's timeline. Only the agenda
 * entries extracted from it belong here; message volume must not fill the week.
 */
class CalendarService
{
    /**
     * @return Collection<int, array{
     *     date: Carbon,
     *     entries: Collection<int, AgendaEntry>,
     * }>
     */
    public function week(User $user, Week $week, CalendarScope $scope): Collection
    {
        $entries = $this->entries($user, $week, $scope);

        return collect($week->days())->map(function (Carbon $day) use ($entries) {
            $key = $day->toDateString();

            return [
                'date' => $day,
                'entries' => $entries->get($key, collect()),
            ];
        });
    }

    /**
     * The "Atrasadas" column: commitments past their day and not finished, on
     * a day somebody said (a day the scan filled in is a place on the agenda,
     * not a debt — `AgendaEntry::dueWasGuessed()`), oldest first. Shown only
     * with the current week, where they leave their own past day so that each
     * shows once. Bounded by the same horizon "Para decidir hoje" asks about.
     *
     * @return Collection<int, AgendaEntry>
     */
    public function overdue(User $user, CalendarScope $scope): Collection
    {
        return AgendaEntry::query()
            ->notADuplicate()
            ->whereIn('kind', AgendaEntryKind::completableCases())
            ->where('done', false)
            ->dayWasSaid()
            ->where('due_date', '<', today()->toDateString())
            ->where('due_date', '>=', today()->subDays(FollowUpQueue::OVERDUE_HORIZON_DAYS)->toDateString())
            ->where(fn (Builder $query) => $this->scoped($query, $user, $scope))
            ->with(['customer:id,name,assigned_to', 'customer.assignedTo:id,name', 'interaction:id,type,user_id'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<string, Collection<int, AgendaEntry>>
     */
    private function entries(User $user, Week $week, CalendarScope $scope): Collection
    {
        return AgendaEntry::query()
            // What a later reading flagged as a second copy of something
            // already here stays off the calendar: a week showing the same
            // commitment three times is the noise this whole flag exists to
            // keep out of the read-outs. The customer's own agenda panel shows
            // it, which is where it can be answered.
            ->notADuplicate()
            // A date column against date strings: `whereBetween` on the
            // timestamps would drop the last day, whose tasks are stored at
            // 00:00 and would fall outside an end-of-day boundary read as a
            // date.
            ->whereBetween('due_date', [$week->start->toDateString(), $week->end->toDateString()])
            ->where(fn (Builder $query) => $this->scoped($query, $user, $scope))
            ->with(['customer:id,name,assigned_to', 'customer.assignedTo:id,name', 'interaction:id,type,user_id'])
            // Unfinished first, then by the clock: an entry with an hour is a
            // fixed point in the day and belongs above the ones that can happen
            // any time. PostgreSQL sorts NULLs last on an ascending order, which
            // is exactly that.
            ->orderBy('done')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (AgendaEntry $entry) => $entry->due_date->toDateString());
    }

    /**
     * "Mine" follows the customer's assignee, including the viewer's own
     * colleague threads. The team board uses Customer::visibleTo() so it never
     * includes another person's colleague thread.
     */
    private function scoped(Builder $query, User $user, CalendarScope $scope): void
    {
        if ($scope === CalendarScope::Mine) {
            $query->whereHas('customer', fn (Builder $customer) => $customer->where('assigned_to', $user->id));

            return;
        }

        // The team's week, with nobody's colleague conversation in it but the
        // viewer's own: the relation reaches threads, the board must not.
        $query->whereHas('customer', fn (Builder $customer) => $customer->visibleTo($user));
    }
}
