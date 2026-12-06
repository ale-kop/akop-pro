<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWhatsappNoticesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // An unchecked checkbox is not submitted at all, so "absent" is the
            // off state and the rule has to accept it — `boolean` alone would
            // pass, but `nullable` is what says the absence is meaningful
            // rather than tolerated.
            'whatsapp_notices' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'whatsapp_notices' => 'avisos no WhatsApp',
        ];
    }
}
