<?php

namespace App\Http\Requests\WhatsApp;

use Illuminate\Foundation\Http\FormRequest;

class StoreSignupSessionRequest extends FormRequest
{
    /**
     * The event travels as JSON inside a form field — its shape changes with
     * the type (FINISH, CANCEL, ERROR), so there is no way to declare the inner
     * keys without starting to reject a new event from Meta.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('payload'))) {
            $this->merge([
                'payload' => json_decode($this->input('payload'), true) ?: [],
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'payload' => ['required', 'array'],
            'payload.event' => ['nullable', 'string', 'max:255'],
        ];
    }
}
