<?php

namespace App\Http\Requests\Superadmin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Confirming your own password to enter a customer's organization.
 *
 * **Deliberately not Laravel's `password.confirm` middleware.** That one
 * remembers for three hours, so entering a second organization — or the same
 * one again after leaving — would not ask again, and the confirmation would
 * belong to the session rather than to this entry. Asking here ties one typed
 * password to one visit to one organization, which is also what the audit line
 * beside it claims.
 *
 * The practical half matters too: `RequirePassword` redirects to a confirmation
 * screen and then sends the browser back to the *intended* URL with a GET —
 * and the URL it would be sending back to is this POST.
 */
class EnterOrganizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route group already carries EnsureSuperadmin; stating it again
        // here is what makes this request safe to reuse if it ever moves.
        return (bool) $this->user()?->can('superadmin');
    }

    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'current_password'],
        ];
    }

    public function messages(): array
    {
        return [
            'password.current_password' => 'Senha incorreta.',
            'password.required' => 'Confirme sua senha para entrar.',
        ];
    }
}
