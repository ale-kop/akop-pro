<?php

namespace App\Actions\Organizations;

use App\Actions\Auth\VerifyEmailAddress;
use App\Enums\UserRole;
use App\Mail\EmailAddressChanged;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Updates a team member's name and role, and asks for a new e-mail.
 *
 * An address an administrator types is not one the member proved, so it goes
 * through the same code a change from the profile does: mailed to the address,
 * answered only from inside the member's own account (`VerifyEmailAddress`).
 * Until then the account keeps the address it had. Writing it straight away
 * would let an administrator point a colleague's account at their own inbox —
 * and refusing the ones already in use, which a direct write has to do, would
 * tell any administrator who has an account here.
 *
 * Taking the address away needs no proof and happens at once.
 */
class UpdateMember
{
    public function __construct(
        private readonly VerifyEmailAddress $verifyEmail,
    ) {}

    /**
     * @param  array{name: string, email: ?string, role: string}  $data
     * @return string|null the new address a code was mailed to, if any
     */
    public function handle(User $member, array $data): ?string
    {
        $this->guardAgainstLastAdmin($member, $data['role']);

        $member->update([
            'name' => $data['name'],
            'role' => $data['role'],
        ]);

        $address = $data['email'] ?? null;

        if ($address === $member->email) {
            return null;
        }

        if ($address === null) {
            $this->removeAddress($member);

            return null;
        }

        $this->verifyEmail->request($member, $address);

        return $address;
    }

    /**
     * The verified address the account just left is told, the same notice a
     * change sends — it is the only place the member would hear about it. One
     * of the sends `MailRecipientContractTest` excuses: it goes to the address
     * being let go.
     */
    private function removeAddress(User $member): void
    {
        $previous = $member->mailableAddress();

        $member->forceFill([
            'email' => null,
            'email_verified_at' => null,
            'pending_email' => null,
            'email_confirmation_code' => null,
            'email_confirmation_expires_at' => null,
        ])->save();

        if ($previous !== null) {
            Mail::to($previous)->queue(new EmailAddressChanged(
                name: $member->name,
                previousAddress: $previous,
                newAddress: null,
            ));
        }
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
