<?php

namespace App\Actions\Auth;

use App\Jobs\SendAccessNotice;
use App\Mail\HandsetChanged;
use App\Models\User;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Mail;

/**
 * Tells the owner that the account let go of its handset — another one was
 * paired, or it was disconnected.
 *
 * The handset is the identity, and an account without a password changes it
 * from any open session. The person at the old number is the one who would want
 * to know, and the sign-in notices go to the new one.
 *
 * Two channels, because neither is enough. WhatsApp reaches the old number only
 * while its 24h window is open (free-form text; Meta drops it otherwise), and
 * the mail needs a verified address. `ENCERRAR` is not offered: it is resolved
 * by the handset, and this one no longer resolves to the account.
 *
 * Never breaks the change it announces: by then it has happened.
 */
class AnnounceHandsetChange
{
    public function handle(User $user, string $previousNumber): void
    {
        // A block and not an arrow function: `dispatch()` returns an object that
        // dispatches when it is destroyed, and returned from the closure that
        // would happen outside the `rescue()`.
        rescue(function () use ($user, $previousNumber) {
            SendAccessNotice::dispatch(
                $user->organization_id,
                $user->getKey(),
                SendAccessNotice::HANDSET_CHANGED,
                to: $previousNumber,
            );
        });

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
