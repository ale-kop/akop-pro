<?php

namespace App\Http\Controllers\Customers;

use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Http\Controllers\Controller;
use App\Http\Requests\AgendaEntryContextRequest;
use App\Http\Requests\StoreAgendaEntryRequest;
use App\Http\Requests\UpdateAgendaEntryRequest;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Support\Agenda\EntryContext;
use App\View\Components\Agenda\EntryDetails;
use App\View\Components\Agenda\EntryStatus;
use App\View\Components\Agenda\MessageLabel;
use App\View\Components\Customers\Agenda;

/**
 * A customer's agenda, from the customer screen: tasks to finish and events to
 * attend.
 *
 * No Action behind any of the three, and that is the project's own rule rather
 * than a shortcut — a bare `create()`, `update()` or `delete()` with nothing
 * else around it belongs in the controller. What the automatic path does is
 * genuinely more than that, and it has an Action of its own
 * (`App\Actions\Agenda\RecordPendingRequests`).
 */
class AgendaEntryController extends Controller
{
    public function store(StoreAgendaEntryRequest $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $entry = $customer->agendaEntries()->create([
            'created_by' => auth()->id(),
            'kind' => $request->enum('kind', AgendaEntryKind::class),
            'title' => $request->validated('title'),
            'description' => $request->validated('description'),
            'due_date' => $request->validated('due_date'),
            'start_time' => $request->validated('start_time'),
            'source' => AgendaEntrySource::Manual,
        ]);

        return response()->json([
            'updatableSlots' => [Agenda::slot($customer)],
            'message' => $entry->kind === AgendaEntryKind::Event ? 'Evento criado.' : 'Tarefa criada.',
        ]);
    }

    /**
     * Content for `#main-modal`: the entry, opened from any list of it — the
     * board, the home, the customer's agenda. What the modal does comes back
     * as the screen underneath (`EntryContext`).
     */
    public function show(AgendaEntryContextRequest $request, Customer $customer, AgendaEntry $agendaEntry)
    {
        $this->authorize('view', $customer);

        return response()->json([
            'content' => EntryDetails::slot($customer, $agendaEntry, EntryContext::fromRequest($request))['content'],
        ]);
    }

    /**
     * The modal's fields, edited in place: title, details or day, one per
     * request (`x-forms.inline-edit`). Works the same on an entry the scan
     * wrote — correcting it is how it becomes the seller's own.
     *
     * The modal is not redrawn: the field redraws itself from `inlineValue`
     * (and the day from `inlineDisplay`), and only the word beside the day
     * comes back (`EntryStatus`) — a redrawn modal would take the person out
     * of the next field they had already clicked into.
     */
    public function update(UpdateAgendaEntryRequest $request, Customer $customer, AgendaEntry $agendaEntry)
    {
        $this->authorize('update', $customer);

        $data = collect($request->validated())->except('context')->all();

        // The form showed this person the description without the customer's
        // words they may not read; saving it must not erase them.
        if (array_key_exists('description', $data)) {
            $data['description'] = $agendaEntry->keepingTheQuoteFrom($request->user(), $data['description']);
        }

        $agendaEntry->update($data);

        // One field edited in place is one key; anything else has no single
        // value to hand back.
        $field = count($data) === 1 ? array_key_first($data) : null;

        return response()->json([
            'updatableSlots' => [
                ...EntryContext::fromRequest($request)->slots($request->user(), $customer, $agendaEntry, details: false),
                EntryStatus::slot($agendaEntry),
            ],
            'message' => 'Alterações salvas.',
            'messageLabel' => MessageLabel::key($agendaEntry),
            'inlineValue' => match ($field) {
                'title' => $agendaEntry->title,
                'description' => (string) $agendaEntry->descriptionFor($request->user()),
                'due_date' => (string) $agendaEntry->due_date?->toDateString(),
                default => null,
            },
            'inlineDisplay' => $field === 'due_date' ? (string) $agendaEntry->dayLabel() : null,
        ]);
    }

    /**
     * Only a task can be ticked.
     *
     * An event is over when its moment passes; there is nothing to complete,
     * and a completed meeting is not a state this product has. The panel draws
     * no checkbox on one — and the check is repeated here because a button is
     * not a permission, the same reason `InteractionController::destroy()`
     * re-reads `loggedByHand()`. The database refuses it too, through
     * `agenda_entries_events_are_never_done`; this is what turns that
     * constraint violation into an answer instead of a 500.
     */
    public function toggle(AgendaEntryContextRequest $request, Customer $customer, AgendaEntry $agendaEntry)
    {
        $this->authorize('update', $customer);

        abort_unless($agendaEntry->completable(), 403);

        $agendaEntry->update(['done' => ! $agendaEntry->done]);

        // A promise is the customer's: kept, not finished (the home's
        // "Me devem" and `FollowUpAction::Complete` say the same).
        $promise = $agendaEntry->kind === AgendaEntryKind::Promise;

        return response()->json([
            'updatableSlots' => EntryContext::fromRequest($request)->slots($request->user(), $customer, $agendaEntry),
            'message' => match (true) {
                $promise && $agendaEntry->done => 'Promessa marcada como cumprida.',
                $promise => 'Promessa reaberta.',
                $agendaEntry->done => 'Tarefa concluída.',
                default => 'Tarefa reaberta.',
            },
            // Said on the entry, where the person was looking, not in a toast.
            'messageLabel' => MessageLabel::key($agendaEntry),
        ]);
    }

    /**
     * "These are two different things" — the other answer to a row the scan
     * flagged as something it had read before.
     *
     * The flag is a suspicion and this is how it is refused. Clearing the
     * column is the whole operation: a null `duplicate_of_id` is an ordinary
     * entry, which is exactly what the person just said it is, and it goes back
     * onto the digest and the calendar without anything else being told.
     *
     * Deliberately not a new column recording that the question was once asked.
     * Remembering would put the row back in front of somebody who has already
     * dealt with it, and the useful half — how often the scan is wrong about
     * this — is read off the weekly report instead, before anybody answers.
     *
     * No Action, by the project's own rule: one `update()` with nothing around
     * it belongs in the controller.
     */
    public function separate(Customer $customer, AgendaEntry $agendaEntry)
    {
        $this->authorize('update', $customer);

        $agendaEntry->update(['duplicate_of_id' => null]);

        return response()->json([
            'updatableSlots' => [Agenda::slot($customer)],
            'message' => 'Separada das outras.',
        ]);
    }

    /**
     * Deleting is also how somebody disagrees with an entry the conversation
     * scan wrote. It does not come back from the messages it was read from:
     * the scan keeps deleted entries in view, and a later pass re-reading that
     * sentence writes nothing (`RecordPendingRequests::rereads()`). A new
     * message asking the same thing again is written, flagged as a repeat of
     * the deleted one.
     */
    public function destroy(AgendaEntryContextRequest $request, Customer $customer, AgendaEntry $agendaEntry)
    {
        $this->authorize('update', $customer);

        $agendaEntry->delete();

        return response()->json([
            'updatableSlots' => EntryContext::fromRequest($request)->slots($request->user(), $customer, $agendaEntry),
            // Gone, so nothing is left in the modal to show.
            'modalIdToClose' => 'main-modal',
            'message' => $agendaEntry->kind === AgendaEntryKind::Event ? 'Evento apagado' : 'Tarefa apagada',
        ]);
    }
}
