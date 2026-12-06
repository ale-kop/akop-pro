<?php

namespace App\Actions\Assistant\Commands;

use App\Enums\AgendaEntryKind;
use App\Models\AgendaEntry;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Written;

/**
 * "desfazer" — takes back the last thing the assistant wrote.
 *
 * This is what makes the write channel acceptable, and it is worth being
 * explicit about why. A confirmation only helps on the path where a model was
 * involved; the grammar commits straight away, and a salesperson typing
 * one-handed will get a customer wrong or a word wrong regardless of who read
 * the message. Undo is the answer to *both*, and it costs one word.
 *
 * Two guards, and the second is the one that matters:
 *
 * - It only ever reaches a record this assistant itself wrote, found through
 *   `metadata->wrote` on an outbound reply, inside the window and not already
 *   undone.
 * - An interaction must still answer `loggedByHand()`. The reference alone
 *   cannot point at a real WhatsApp message today, and that is exactly why the
 *   check is here: a message a customer actually sent is a record of what was
 *   said, and this channel must not become a way to delete one by accident.
 */
class UndoCommand implements AssistantCommand
{
    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $write = AssistantMessage::lastWriteFor($seller);

        if (! $write) {
            return 'Não tem nada recente pra desfazer. '.
                'Você pode apagar direto na ficha do cliente, no AKOP Pro.';
        }

        $removed = match ($write['type']) {
            Written::AGENDA_ENTRY => $this->agendaEntry($seller, $write['id']),
            Written::AGENDA_ENTRY_DONE => $this->reopen($seller, $write['id']),
            Written::INTERACTION => $this->interaction($seller, $write['id']),
            default => null,
        };

        if (! $removed) {
            // The row is gone already — deleted from the screen, or the customer
            // removed with it. Saying so beats reporting a success that did
            // nothing, and beats an error for something that is already true.
            return 'Isso já não está mais lá.';
        }

        AssistantMessage::find($write['message_id'])?->markWriteUndone();

        return Reply::compose([$removed]);
    }

    private function agendaEntry(User $seller, int $id): ?string
    {
        // Explicit eager load: a single-row fetch does not arm strict mode, so a
        // missing with() here lazy-loads inside a policy check on a queue.
        $entry = AgendaEntry::with('customer')->find($id);

        if (! $entry?->customer || ! $seller->can('update', $entry->customer)) {
            return null;
        }

        $label = $entry->kind->label();
        $title = $entry->title;

        $entry->delete();

        return "🗑️ {$label} apagad".($entry->kind === AgendaEntryKind::Event ? 'o' : 'a').": {$title}";
    }

    /**
     * The opposite of `agendaEntry()` above, and the reason the two writes carry
     * different types.
     *
     * `concluir` ticked this off; undoing that has to put it back on the list.
     * Deleting it — which is what one shared type would have done — would throw
     * away the commitment the salesperson was trying to restore, and it is the
     * `desfazer` right after a mistaken completion that would do it.
     */
    private function reopen(User $seller, int $id): ?string
    {
        $entry = AgendaEntry::with('customer')->find($id);

        // Not done any more means somebody already reopened it, on the screen or
        // here. Reporting a success that changed nothing is what
        // `handle()`'s null branch exists to avoid.
        if (! $entry?->done || ! $entry->customer || ! $seller->can('update', $entry->customer)) {
            return null;
        }

        $entry->update(['done' => false]);

        return "↩️ De volta pra sua agenda: {$entry->title}";
    }

    private function interaction(User $seller, int $id): ?string
    {
        $interaction = Interaction::with('customer')->find($id);

        if (! $interaction?->loggedByHand() || ! $interaction->customer
            || ! $seller->can('update', $interaction->customer)) {
            return null;
        }

        $interaction->delete();

        return '🗑️ Registro apagado do histórico do '.$interaction->customer->name.'.';
    }
}
