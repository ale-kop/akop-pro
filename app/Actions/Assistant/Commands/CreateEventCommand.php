<?php

namespace App\Actions\Assistant\Commands;

use App\Enums\AgendaEntryKind;
use App\Enums\AssistantIntent;
use App\Models\Customer;
use App\Support\Assistant\Draft;
use Illuminate\Support\Str;

/**
 * "evento do João: reunião quinta às 15h" — something that happens, and is over
 * once it has.
 */
class CreateEventCommand extends CreateAgendaEntryCommand
{
    protected function kind(): AgendaEntryKind
    {
        return AgendaEntryKind::Event;
    }

    protected function intent(): AssistantIntent
    {
        return AssistantIntent::CreateEvent;
    }

    /**
     * An event with no day is not an event, so a payload with no date in it is
     * treated as an incomplete command rather than written without one — which
     * lands the salesperson on `missing()` and a worked example, the same place
     * an empty tail lands them.
     *
     * That check lives here and not in the base class because a *task* without
     * a date is perfectly ordinary: "ligar quando sobrar um tempo" is a note to
     * self, and refusing it would push people back to their phone's notes app.
     * `StoreAgendaEntryRequest::after()` states the same rule for the screen.
     */
    public function draft(Customer $customer, ?string $payload, ?string $hint): ?Draft
    {
        $draft = parent::draft($customer, $payload, $hint);

        return $draft?->field('due_date') ? $draft : null;
    }

    public function missing(Customer $customer): string
    {
        return "Qual evento você quer marcar com o {$customer->name}, e quando? ".
            'Exemplo: *evento do '.Str::before($customer->name, ' ').': reunião quinta às 15h*';
    }
}
