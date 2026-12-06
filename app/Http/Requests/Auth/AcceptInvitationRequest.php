<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * No `current_password` here, unlike `ChangePasswordRequest`: there is no current
 * password to know. What authorizes this request is the signature on the URL,
 * checked by the `signed` middleware before anything else runs, plus the account
 * still being in the pending state.
 */
class AcceptInvitationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // The same minimum the other three ways of setting a password ask for.
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }

    public function attributes(): array
    {
        return [
            'password' => 'senha',
        ];
    }
}
