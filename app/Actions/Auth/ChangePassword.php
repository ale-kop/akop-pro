<?php

namespace App\Actions\Auth;

use App\Models\User;

/**
 * Changes the password of whoever is signed in, and closes every other door
 * that was open under the old one.
 *
 * Changing a password is what somebody does after suspecting the old one leaked.
 * Leaving the other browser sessions alive would make the act cosmetic: whoever
 * got in stays in.
 */
class ChangePassword
{
    public function __construct(
        private readonly RevokeSessions $revokeSessions,
    ) {}

    public function handle(User $user, string $password): void
    {
        // The `hashed` cast on the model does the hashing.
        $user->update(['password' => $password]);

        // The same lever every other trigger pulls, rather than
        // `logoutOtherDevices()`: that one only reaches sessions holding a
        // password hash, and leaves the "lembrar de mim" cookies of the other
        // browsers alone. The policy behind this endpoint is self-only
        // (`UserPolicy::update`), so the browser asking is the account's own and
        // is the one kept.
        $this->revokeSessions->exceptThisBrowser($user);
    }
}
