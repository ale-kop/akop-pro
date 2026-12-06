<?php

namespace App\Support\Assistant;

/**
 * What a write actually produced.
 *
 * The text goes into the bubble; the record is what `desfazer` needs to find it
 * again. They travel together because they are decided together — a command
 * that reported one thing and stored a reference to another would make undo
 * remove something the salesperson was never told about.
 */
final class Written
{
    /**
     * A task or an event — one `AgendaEntry` either way.
     *
     * The **value** stays `'task'` on purpose, even though the constant no
     * longer does. It is written into `assistant_messages.metadata` and read
     * back by `desfazer` minutes later, so changing the string would quietly
     * strand every write already in flight — the undo would find no branch, say
     * "isso já não está mais lá", and leave the row it was asked to remove.
     */
    public const AGENDA_ENTRY = 'task';

    /**
     * An entry this assistant ticked off, as opposed to one it created.
     *
     * A separate type rather than a flag, because `desfazer` does the opposite
     * thing with each: undoing a creation deletes the row, and undoing a
     * completion has to put it back on the list. Sharing `AGENDA_ENTRY` would
     * make "desfazer" throw away the task it was asked to reopen — which is the
     * one outcome an undo must never produce.
     */
    public const AGENDA_ENTRY_DONE = 'task_done';

    public const INTERACTION = 'interaction';

    public function __construct(
        public readonly string $text,
        public readonly string $recordType,
        public readonly int $recordId,
    ) {}

    /**
     * @return array{type: string, id: int}
     */
    public function record(): array
    {
        return ['type' => $this->recordType, 'id' => $this->recordId];
    }
}
