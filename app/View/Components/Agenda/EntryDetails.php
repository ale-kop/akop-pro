<?php

namespace App\View\Components\Agenda;

use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Support\Agenda\EntryContext;
use App\View\Components\Concerns\Renderable;
use App\View\Components\Customers\Timeline;
use Illuminate\View\Component;

/**
 * One agenda entry in `#main-modal`: what it is, when, for whom, where it came
 * from — and every act on it (concluir, editar, apagar), so no list has to
 * carry them on each row.
 *
 * A slot, so an act in the modal redraws the modal too: ticked here, it says
 * "Reabrir" at once instead of offering to finish what is already finished.
 */
class EntryDetails extends Component
{
    use Renderable;

    public const SLOT_ID = 'agenda-entry-slot';

    /** "ver no histórico", when the message it was read from is the viewer's to read. */
    public ?string $historyUrl;

    public function __construct(
        public Customer $customer,
        public AgendaEntry $entry,
        public EntryContext $context = new EntryContext,
    ) {
        $entry->loadMissing(['interaction:id,type,user_id', 'customer.assignedTo:id,name']);

        $this->historyUrl = $entry->interaction?->textVisibleTo(auth()->user())
            ? Timeline::historyUrl($customer, $entry->interaction->id)
            : null;
    }

    public static function slot(Customer $customer, AgendaEntry $entry, EntryContext $context = new EntryContext): array
    {
        return (new static($customer, $entry, $context))->toSlot();
    }

    public function render()
    {
        return view('agenda.partials.entry-details', ['slotId' => static::SLOT_ID]);
    }
}
