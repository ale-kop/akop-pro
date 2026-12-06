<?php

namespace App\Actions\Agenda;

use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Services\PendingRequestService;
use App\Support\Assistant\Moment;
use App\Support\Conversation\ConversationReading;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Writes the visits and meetings both sides agreed to, and moves or removes
 * them when a later message says so.
 *
 * The fifth thing {@see RecordPendingRequests} concludes from one pass, in
 * its own action the way the deal and the highlights are. The model has
 * already been checked against the messages
 * ({@see PendingRequestService::normalizeAppointments()}); what is left is
 * what depends on the clock and the database. The spec is
 * docs-and-specs/scan-appointments.md.
 *
 * An event is the kind a seller acts on, by driving to it, so it is held to
 * more than a task:
 *
 * - **A day somebody said, or nothing.** No three-day fallback and no task in
 *   its place: an appointment with an invented day is an appointment nobody
 *   made.
 * - **Counted from the day the phrase was sent**, never from today, and from
 *   the message the phrase is in rather than the one agreeing to it: "amanhã
 *   às 9h?" just before midnight and "fechado" just after are one morning.
 *   Read again on a later pass, the phrase lands on the same morning, which
 *   is what makes moving an event in either direction safe. A task's deadline
 *   counts from its message's day too; that it only moves earlier is
 *   {@see RecordPendingRequests::bringForward()}'s own decision.
 * - **An hour with no day is the day it was said**, when that hour is still
 *   ahead of the message. "Às 16:30?" at lunchtime means today; the same
 *   question at seven in the evening names no day, and writes nothing.
 * - **Nothing in the past**, and nothing beyond
 *   {@see RecordPendingRequests::MAX_DEADLINE_DAYS}, for the roll-forward
 *   reason that constant gives.
 * - **Only an event the scan wrote is moved or cancelled**, still live, and
 *   only from a message newer than the one it came from. One a person typed
 *   is theirs.
 */
class RecordAppointments
{
    /**
     * @return int how many events were written
     */
    public function handle(Customer $customer, ConversationReading $reading): int
    {
        // The messages that already made an event, before this pass touches
        // anything. Read again, such a message is the same agreement, wherever
        // its event has since been moved or whether it was removed. Taken now
        // rather than checked per item, because one message can carry several
        // days ("visitas: 10/09, 17/09, 24/09") and the second of them is not a
        // repeat of the first.
        $read = AgendaEntry::withTrashed()
            ->where('customer_id', $customer->getKey())
            ->where('kind', AgendaEntryKind::Event)
            ->whereNotNull('interaction_id')
            ->pluck('interaction_id')
            ->all();

        // Cancelled before anything is written, so a re-read of the sentence
        // that made it finds the removed row and leaves it removed.
        foreach ($reading->cancelled as $change) {
            $event = $this->changeable($customer, $change);

            // Which message called it off, so a removal by the scan can be
            // told apart from one by the seller: the after-audit's bar is
            // "none removed without such a message".
            $event?->update(['changed_by_interaction_id' => $change['interaction_id']]);
            $event?->delete();
        }

        foreach ($reading->rescheduled as $change) {
            $event = $this->changeable($customer, $change);

            if (! $event) {
                continue;
            }

            [$date, $time] = $this->when($change['when'], $change['when_said_on']);

            // "Pode ser às 19h?" moves the hour and keeps the day.
            if (! $date && $time) {
                $date = $event->due_date;
            }

            if ($this->believable($date, $time)) {
                $event->update(['due_date' => $date, 'start_time' => $time, 'changed_by_interaction_id' => $change['interaction_id']]);
            }
        }

        $written = 0;

        foreach ($reading->appointments as $appointment) {
            [$date, $time] = $this->when($appointment['when'], $appointment['when_said_on']);

            if (in_array($appointment['interaction_id'], $read, true)
                || ! $this->believable($date, $time)
                || $this->alreadyOnTheAgenda($customer, $appointment, $date, $time)) {
                continue;
            }

            $customer->agendaEntries()->create([
                'created_by' => null,
                'kind' => AgendaEntryKind::Event,
                'title' => Str::limit($appointment['title'], 255, ''),
                'description' => "“{$appointment['quote']}”",
                'due_date' => $date,
                'due_quoted' => true,
                'start_time' => $time,
                'source' => AgendaEntrySource::Auto,
                'interaction_id' => $appointment['interaction_id'],
            ]);

            $written++;
        }

        return $written;
    }

    /**
     * The day and hour of a phrase, counted from the day it was said.
     *
     * @return array{0: ?Carbon, 1: ?string}
     */
    private function when(string $phrase, Carbon $saidOn): array
    {
        return Moment::parseSaidAt($phrase, $saidOn);
    }

    /**
     * Whether a day is one an appointment can still be on.
     */
    private function believable(?Carbon $date, ?string $time): bool
    {
        if (! $date || $date->gt(now()->addDays(RecordPendingRequests::MAX_DEADLINE_DAYS))) {
            return false;
        }

        if ($date->isSameDay(now())) {
            return ! $time || $time >= now()->format('H:i');
        }

        return $date->isFuture();
    }

    /**
     * Whether this appointment is already written, or was and was removed.
     *
     * The model's own `duplicate_of` first, then the one fact that is not a
     * judgement: the same customer on the same day at the same hour. It also
     * catches an event the seller typed before the scan read the conversation.
     * An hour on only one side still matches, since "quinta" and "quinta às
     * 17h" are one class.
     *
     * A removed event blocks only the sentence that made it: one deleted after
     * the agreement was said is that agreement, and one deleted before it is a
     * new booking for the same slot.
     *
     * @param  array{interaction_id: int, said_on: Carbon, duplicate_of: ?int}  $appointment
     */
    private function alreadyOnTheAgenda(Customer $customer, array $appointment, Carbon $date, ?string $time): bool
    {
        if ($appointment['duplicate_of'] !== null
            && AgendaEntry::withTrashed()->whereKey($appointment['duplicate_of'])->where('kind', AgendaEntryKind::Event)->exists()) {
            return true;
        }

        return AgendaEntry::withTrashed()
            ->where('customer_id', $customer->getKey())
            ->where('kind', AgendaEntryKind::Event)
            ->whereDate('due_date', $date)
            ->get()
            ->filter(fn (AgendaEntry $event) => ! $time || ! $event->time() || $event->time() === $time)
            ->contains(fn (AgendaEntry $event) => ! $event->trashed() || $event->deleted_at->gte($appointment['said_on']));
    }

    /**
     * The event a change names, when the change is allowed to touch it.
     *
     * @param  array{id: int, said_on: Carbon}  $change
     */
    private function changeable(Customer $customer, array $change): ?AgendaEntry
    {
        $event = AgendaEntry::query()
            ->where('customer_id', $customer->getKey())
            ->where('kind', AgendaEntryKind::Event)
            ->where('source', AgendaEntrySource::Auto)
            ->with('interaction:id,occurred_at')
            ->find($change['id']);

        $said = $event?->interaction?->occurred_at;

        return $said && $change['said_on']->gt($said) ? $event : null;
    }
}
