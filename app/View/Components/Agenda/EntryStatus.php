<?php

namespace App\View\Components\Agenda;

use App\Models\AgendaEntry;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * What state an entry is in, beside its day in the modal: "Atrasada", "Vence
 * hoje", "Concluída".
 *
 * A slot of its own because the day is edited in place (`x-forms.inline-edit`)
 * and a save must not redraw the modal around it — the person may already be
 * in the next field. Moving the day changes this word, so this word alone
 * comes back.
 */
class EntryStatus extends Component
{
    use Renderable;

    public const SLOT_ID = 'agenda-entry-status-slot';

    /** @var array{0: string, 1: string}|null the words and their colour */
    public ?array $status;

    public function __construct(public AgendaEntry $entry)
    {
        $this->status = match (true) {
            $entry->done => ['Concluída', 'text-good-ink'],
            ! $entry->completable() => null,
            ! $entry->due_date => null,
            $entry->dueWasGuessed() => ['Sem prazo combinado', 'text-muted'],
            $entry->overdue() => ['Atrasada', 'text-bad-ink'],
            $entry->due_date->isToday() => ['Vence hoje', 'text-hot-ink'],
            default => null,
        };
    }

    public static function slot(AgendaEntry $entry): array
    {
        return (new static($entry))->toSlot();
    }

    public function render()
    {
        return view('agenda.partials.entry-status', ['slotId' => static::SLOT_ID]);
    }
}
