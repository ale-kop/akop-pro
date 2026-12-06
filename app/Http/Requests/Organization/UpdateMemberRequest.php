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
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('users', 'email')
                    ->ignore($this->route('member'))
                    ->whereNull('deleted_at'),
            ],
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
