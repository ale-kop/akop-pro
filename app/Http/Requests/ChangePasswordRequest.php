<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Knowing the session is not the same as knowing the account. An
            // unlocked machine is the ordinary way a session outlives its owner,
            // and this is the only thing standing between that and a takeover.
            'current_password' => ['required', 'current_password'],

            // `min:8` is what RegisterRequest and ResetPasswordRequest already
            // ask for — the three ways of setting a password agree.
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.current_password' => 'A senha atual não confere.',
            'password.different' => 'A nova senha precisa ser diferente da atual.',
        ];
    }

    public function attributes(): array
    {
        return [
            'current_password' => 'senha atual',
            'password' => 'nova senha',
        ];
    }
}
