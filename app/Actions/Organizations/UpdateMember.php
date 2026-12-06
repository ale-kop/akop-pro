<?php

namespace App\Actions\Organizations;

use App\Enums\UserRole;
use App\Mail\EmailAddressChanged;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Updates a team member's name, e-mail and role.
 *
 * An address an administrator types is not one the member proved, so changing
 * it leaves the account with an **unverified** address: it receives nothing,
 * recovery included (`User::mailableAddress()`), until the member confirms it
 * from their own account. Without that, editing a colleague's e-mail and then
 * asking for "esqueci a senha" would be an administrator choosing somebody
 * else's password — the one thing nobody but the owner may do.
 */
class UpdateMember
{
    /**
     * @param  array{name: string, email: string, role: string}  $data
     */
    public function handle(User $member, array $data): User
    {
        $this->guardAgainstLastAdmin($member, $data['role']);

        $previous = $member->mailableAddress();

        $member->fill([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
        ]);

        if ($member->isDirty('email')) {
            $member->forceFill([
                'email_verified_at' => null,
                'pending_email' => null,
                'email_confirmation_code' => null,
                'email_confirmation_expires_at' => null,
            ]);
        }

        $member->save();

        // The verified address the account just left is told, the same notice
        // a change from the profile sends — it is the only place the member
        // would hear about it. One of the sends `MailRecipientContractTest`
        // excuses: it goes to the address being let go.
        if ($previous !== null && $member->wasChanged('email')) {
            Mail::to($previous)->queue(new EmailAddressChanged(
                name: $member->name,
                previousAddress: $previous,
                newAddress: $member->email,
            ));
        }

        return $member;
    }

    /**
     * Demoting the only administrator locks the whole organization out: nobody
     * can manage the team or the numbers any more — not even undo it.
     */
    private function guardAgainstLastAdmin(User $member, string $role): void
    {
        if ($member->role !== UserRole::Admin || $role === UserRole::Admin->value) {
            return;
        }

        if (! User::admins()->whereKeyNot($member->getKey())->exists()) {
            throw ValidationException::withMessages([
                'role' => 'A organização precisa de pelo menos um administrador.',
            ]);
        }
    }
}
