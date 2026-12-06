<?php

namespace App\View\Components\Agenda;

use App\Models\AgendaEntry;
use Illuminate\View\Component;

/**
 * Where the answer to an act on an entry is said: a small pill on the entry
 * itself, in the toast's colour, that fades on its own (`message-label.js`).
 *
 * Every place an entry is drawn carries one — the board's card, the home's
 * row, the customer's agenda, the modal — and the response names it by
 * `key()` (`messageLabel`). The toast at the top of the page is pushed into
 * the flow and moves everything under it; the person was looking at the
 * entry, so the entry is where it is said.
 */
class MessageLabel extends Component
{
    public function __construct(public AgendaEntry $entry) {}

    /** The name the label answers to, on the page and in the response. */
    public static function key(AgendaEntry $entry): string
    {
        return 'entry-'.$entry->getKey();
    }

    public function render()
    {
        return view('components.agenda.message-label', ['labelKey' => static::key($this->entry)]);
    }
}
