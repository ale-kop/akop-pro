<?php

namespace App\Actions\WhatsApp;

use App\Models\User;
use App\Models\WhatsappNumber;

/**
 * Makes the business line a salesperson just connected theirs —
 * `whatsapp_numbers.user_id`, which says whose the customer conversations on it
 * are and is what `SendWhatsAppMessage::from()` sends through.
 *
 * It used to bind the other half too — `users.whatsapp_number`, the handset that
 * *is* this person — on the grounds that in Coexistence the two are the same
 * phone. That was an assumption, and the day a different number got through it
 * rewrote the person's login number in silence. The application now enforces
 * the equality instead (`ConnectWhatsappAccount::guardTheLineIsTheLoginHandset()`),
 * so the line connected *is* the handset the person already signs in with, and
 * binding it again could only ever repeat what was already true — or, through a
 * bug, undo it. See AGENTS.md, "The business line is the login
 * handset".
 *
 * **Possession wins over a prior owner here, and that is deliberate.**
 * `ConnectWhatsappAccount::syncNumbers()` leaves an owned line alone, because
 * reconnecting renews a token and says nothing about who holds which phone.
 * This runs on a different fact: one named salesperson stood at one handset and
 * completed Meta's flow for it. That is the stronger claim, so it overwrites —
 * the same claim `PairSellerNumber::bind()` makes when the handset is paired.
 */
class ClaimNumberForSeller
{
    /**
     * @param  string|null  $phoneNumberId  what Meta's popup reported it onboarded
     */
    public function handle(User $seller, ?string $phoneNumberId): ?WhatsappNumber
    {
        // Only the number the popup named. With nothing reported there is no way
        // to tell which of a WABA's numbers this person was standing at, and
        // guessing would hand them somebody else's line — `syncNumbers()` has
        // already stamped them as the owner of whatever was newly created, which
        // is the most that can honestly be inferred.
        if (blank($phoneNumberId)) {
            return null;
        }

        $number = WhatsappNumber::firstWhere('phone_number_id', $phoneNumberId);

        if (! $number) {
            return null;
        }

        $number->update(['user_id' => $seller->getKey()]);

        return $number;
    }
}
