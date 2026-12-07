<?php

namespace App\Http\Requests\Concerns;

/**
 * Asks for the account's password before a change to how it is signed into.
 *
 * A session proves somebody is at a browser that was signed in, which an
 * unlocked machine also does. Changing the handset or turning the hardened mode
 * off hands the account over, so they ask what `ChangePasswordRequest` asks.
 *
 * Only an account that has a password is asked: one that signs in from its
 * handset has none to give, and `AnnounceHandsetChange` is what answers there.
 *
 * The routes using it share one throttle (`password-check`), or an open session
 * could guess through whichever of them is not limited.
 */
trait ConfirmsCurrentPassword
{
    /**
     * Before the rules, so somebody else's account answers 403 rather than a
     * question about a password.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('user'));
    }

    /**
     * @return array<string, list<string>>
     */
    protected function currentPasswordRules(bool $needed = true): array
    {
        return $needed && $this->route('user')->hasPassword()
            ? ['current_password' => ['required', 'string', 'current_password']]
            : [];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'Digite a sua senha para confirmar.',
            'current_password.current_password' => 'A senha não confere.',
        ];
    }
}
