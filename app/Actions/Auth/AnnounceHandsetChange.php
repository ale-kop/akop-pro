<?php

namespace App\Actions\Auth;

use App\Mail\HandsetChanged;
use App\Models\User;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Mail;

/**
 * Tells the owner, by mail, that the account let go of its handset — another
 * one was paired, or it was disconnected.
 *
 * The handset is the identity, and an account without a password changes it
 * from any open session, while the sign-in notices go to the new number.
 *
 * Mail only, and nothing for an account with no verified address (owner,
 * 2026-12-07): no WhatsApp message goes to the old number.
 *
 * Never breaks the change it announces: by then it has happened.
 */
class AnnounceHandsetChange
{
    public function handle(User $user, string $previousNumber): void
    {
        if ($user->mailableAddress() === null) {
            return;
        }

        rescue(fn () => Mail::to($user->mailableAddress())->queue(new HandsetChanged(
            name: $user->name,
            previousNumber: PhoneNumber::display($previousNumber),
            replaced: $user->hasVerifiedWhatsapp(),
        )));
    }
}
