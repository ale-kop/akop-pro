<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmailRequest extends FormRequest
{
    use NormalizesEmail;

    public function rules(): array
    {
        return [
            // Refused here as well as at confirmation: a code mailed to an
            // address another account holds could never be used, and the
            // person would wait on it for nothing. Confirmation checks again,
            // because the address can be taken while the code is on its way.
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore(auth()->id())],
        ];
    }
}
