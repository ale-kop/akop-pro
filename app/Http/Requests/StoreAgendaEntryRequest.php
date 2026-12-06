<?php

namespace App\Http\Requests;

use App\Enums\AgendaEntryKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The ceilings the customer panel writes an agenda entry under — and, through
 * `CreateAgendaEntryCommand`, the ones the WhatsApp assistant is held to as
 * well. One list, so the phone and the screen cannot come to accept different
 * things.
 */
class StoreAgendaEntryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // `only()` and not the bare enum rule: a promise is written by
            // `RecordPendingRequests` out of something the customer said, and
            // one posted here would carry neither the sentence nor the message
            // that proves it. Hiding it from the picker is not enough — the
            // assistant posts through this same validator.
            'kind' => ['required', Rule::enum(AgendaEntryKind::class)
                ->only(AgendaEntryKind::creatableCases())],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'due_date' => ['nullable', 'date'],

            // `date_format` and not `date`: "15:00" parsed as a date is today
            // at three in the afternoon, which validates and then writes a
            // timestamp into a `time` column. The format is what the browser's
            // own `<input type="time">` submits.
            'start_time' => ['nullable', 'date_format:H:i'],
        ];
    }

    /**
     * An event has to happen on a day. A task does not — "ligar quando sobrar
     * um tempo" is a legitimate note to self, and refusing it would push people
     * back to writing tasks in their phone's notes app.
     */
    public function after(): array
    {
        return [
            function ($validator) {
                if ($this->enum('kind', AgendaEntryKind::class) === AgendaEntryKind::Event
                    && blank($this->input('due_date'))) {
                    $validator->errors()->add('due_date', 'Um evento precisa de uma data.');
                }
            },
        ];
    }
}
