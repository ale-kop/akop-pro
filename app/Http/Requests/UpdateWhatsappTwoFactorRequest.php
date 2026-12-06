<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWhatsappTwoFactorRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // An unchecked switch is not submitted at all, so "absent" is the
            // off state and the rule has to accept it — the same reasoning
            // `UpdateWhatsappNoticesRequest` spells out beside it.
            'whatsapp_two_factor' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'whatsapp_two_factor' => 'confirmação pelo WhatsApp',
        ];
    }
}
