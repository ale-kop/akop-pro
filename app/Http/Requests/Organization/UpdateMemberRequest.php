<?php

namespace App\Http\Requests\Organization;

use App\Enums\UserRole;
use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMemberRequest extends FormRequest
{
    use NormalizesEmail;

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // Optional: a member who joined from the handset has none, and
            // saving their name or role must not require inventing one.
            //
            // No `unique`, for the reason `UpdateEmailRequest` gives: the
            // address only reaches the account through a code mailed to it.
            'email' => ['nullable', 'email', 'max:255'],
            'role' => ['required', Rule::enum(UserRole::class)],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'email' => 'e-mail',
            'role' => 'papel',
        ];
    }
}
