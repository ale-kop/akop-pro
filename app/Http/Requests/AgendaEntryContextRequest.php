<?php

namespace App\Http\Requests;

use App\Enums\CalendarScope;
use App\Support\Agenda\EntryContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An act on an agenda entry that names the screen it came from
 * (`EntryContext`): opening it in the modal, finishing it, deleting it.
 * Authorization is the controller's, against the customer.
 */
class AgendaEntryContextRequest extends FormRequest
{
    public function rules(): array
    {
        return static::contextRules();
    }

    /** @return array<string, array<int, mixed>> */
    public static function contextRules(): array
    {
        return [
            'context' => ['nullable', 'array'],
            'context.page' => ['nullable', Rule::in(EntryContext::PAGES)],
            'context.week' => ['nullable', 'date'],
            'context.scope' => ['nullable', Rule::enum(CalendarScope::class)],
        ];
    }
}
