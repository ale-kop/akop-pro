<?php

namespace App\Http\Requests;

use App\Models\AgendaEntry;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Editing an entry in place: its title, its details and its day — one at a
 * time, since each is an `x-forms.inline-edit` of its own in the modal, so
 * every field is `sometimes`. The kind,
 * the hour and where it came from stay as they were — the ceilings are
 * `StoreAgendaEntryRequest`'s, so an entry cannot be edited into something
 * it could not have been created as.
 */
class UpdateAgendaEntryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            // Which screen to redraw (`EntryContext`), not a column.
            ...AgendaEntryContextRequest::contextRules(),
        ];
    }

    /**
     * An event still has to happen on a day (see StoreAgendaEntryRequest) —
     * asked only of a request that touches the day, or saving the title of an
     * event would be refused for a date it never mentioned.
     */
    public function after(): array
    {
        return [
            function ($validator) {
                $entry = $this->route('agendaEntry');

                if ($entry instanceof AgendaEntry && ! $entry->completable() && $this->has('due_date') && blank($this->input('due_date'))) {
                    $validator->errors()->add('due_date', 'Um evento precisa de uma data.');
                }
            },
        ];
    }
}
