<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ConfirmsCurrentPassword;
use Illuminate\Foundation\Http\FormRequest;

class UpdateWhatsappTwoFactorRequest extends FormRequest
{
    use ConfirmsCurrentPassword;

    public function rules(): array
    {
        return [
            // An unchecked switch is not submitted at all, so "absent" is the
            // off state and the rule has to accept it — the same reasoning
            // `UpdateWhatsappNoticesRequest` spells out beside it.
            'whatsapp_two_factor' => ['nullable', 'boolean'],

            // Off only: turning it on takes nothing away from the owner.
            ...$this->currentPasswordRules(
                needed: $this->route('user')->whatsapp_two_factor && ! $this->boolean('whatsapp_two_factor'),
            ),
        ];
    }

    public function attributes(): array
    {
        return [
            'whatsapp_two_factor' => 'confirmação pelo WhatsApp',
        ];
    }
}
