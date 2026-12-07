<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEmailRequest extends FormRequest
{
    use NormalizesEmail;

    public function rules(): array
    {
        return [
            // No `unique`: refusing a taken address here would tell anybody
            // signed in who else has an account. The code goes out either way,
            // and `VerifyEmailAddress::confirm()` says the address is taken to
            // whoever proved they read its inbox.
            'email' => ['required', 'email', 'max:255'],
        ];
    }
}
