<?php

namespace App\Actions\Assistant\Commands;

use App\Enums\AgendaEntryKind;
use App\Enums\AssistantIntent;
use App\Models\Customer;
use Illuminate\Support\Str;

/**
 * "tarefa do João: ligar sexta" — something to do, with a deadline if one was
 * said and none if it was not.
 */
class CreateTaskCommand extends CreateAgendaEntryCommand
{
    protected function kind(): AgendaEntryKind
    {
        return AgendaEntryKind::Task;
    }

    protected function intent(): AssistantIntent
    {
        return AssistantIntent::CreateTask;
    }

    public function missing(Customer $customer): string
    {
        return "O que você quer anotar como tarefa do {$customer->name}? ".
            'Exemplo: *tarefa do '.Str::before($customer->name, ' ').': ligar sexta*';
    }
}
