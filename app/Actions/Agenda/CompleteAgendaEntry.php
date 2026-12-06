<?php

namespace App\Actions\Agenda;

use App\Actions\Assistant\Commands\CompleteTaskCommand;
use App\Jobs\HandleAssistantCommand;
use App\Models\AgendaEntry;
use App\Models\User;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Written;

/**
 * Ticks one agenda entry off, from the assistant.
 *
 * An Action by this project's own rule rather than by habit: it has two distinct
 * call sites — {@see CompleteTaskCommand}, when the message named the entry
 * clearly enough to leave one, and
 * {@see HandleAssistantCommand::answeredPendingCompletion()}, when the reply was
 * a number against a list — and what they share is not the `update()` but
 * everything around it. The policy check, the four ways this can legitimately do
 * nothing, and the sentence the salesperson reads all have to be the same
 * whichever path arrived, and as two copies the confirmation and the undo would
 * be the first pair to drift.
 *
 * **It returns a {@see Written}, exactly as `WriteCommand::commit()` does**, and
 * for the same reason: the text goes into the bubble and the record is what
 * `desfazer` needs to find this again. A completion that reported one entry and
 * stored another would reopen something the salesperson was never told about.
 *
 * The record type is `Written::AGENDA_ENTRY_DONE` and not `AGENDA_ENTRY`, which
 * is the whole reason that constant exists: undoing a *creation* deletes the
 * row, and undoing a completion must put it back on the list. One type for both
 * would make "desfazer" throw away the task it was asked to reopen.
 */
class CompleteAgendaEntry
{
    /**
     * Null for every reason this may legitimately do nothing — the entry is
     * gone, its customer is gone, this salesperson may not touch it, it is an
     * event, or somebody already ticked it off on the screen. The caller says
     * so; none of them is an error.
     */
    public function handle(User $seller, AgendaEntry $entry): ?Written
    {
        // Re-checked here rather than trusted from the list that offered it:
        // minutes pass between a numbered list and the number, and the row may
        // have been finished, deleted or reassigned on the screen since.
        if (! $entry->completable() || $entry->done) {
            return null;
        }

        // `can('update')` and not `view`: this changes a record. The check is on
        // the entry's own customer, the way `UndoCommand` checks the record it
        // is about to remove — nothing here resolved a customer from a name, so
        // there is no earlier check to inherit.
        if (! $entry->customer || ! $seller->can('update', $entry->customer)) {
            return null;
        }

        $entry->update(['done' => true]);

        return new Written(
            Reply::compose([
                '✅ Concluída: '.$entry->title,
                '',
                'Se não era isso, responda *desfazer*.',
            ], $entry->customer),
            Written::AGENDA_ENTRY_DONE,
            $entry->getKey(),
        );
    }
}
