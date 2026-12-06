<?php

namespace App\Exceptions;

use App\Models\User;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Reported — never thrown — when binding a handset takes it off somebody in
 * **another** organization.
 *
 * A WhatsApp number is globally unique across the whole application, so
 * `PairSellerNumber::bind()` has to release whoever held it before it can write
 * the new row. Inside one organization that is an ordinary event: the same
 * person changed handsets, or a corporate line moved to the next salesperson,
 * and releasing is exactly right. Across organizations it is the same operation
 * with a very different meaning — one customer's assistant channel goes dark so
 * that another customer's can come up, and *nothing anywhere says so*. The
 * person who lost it sees notices stop arriving and their commands ignored, and
 * has no reason to connect that to somebody else's onboarding.
 *
 * Refusing instead is the wrong answer, and the reasoning is in `bind()`: the
 * one who just sent the message is demonstrably standing at the handset, while
 * the old row is as likely as not a salesperson who changed companies and left
 * a pairing nobody undid. Refusing would make that stale row permanent and put
 * the fix behind support.
 *
 * So the operation proceeds and this goes to Flare instead. Rare enough that
 * one report per occurrence is readable, and specific enough to act on: it
 * names both sides, which is what a support conversation about "my WhatsApp
 * stopped working" needs and cannot otherwise get.
 */
class WhatsappNumberReassigned extends RuntimeException
{
    /**
     * @param  Collection<int, User>  $released
     */
    public static function acrossOrganizations(string $whatsappNumber, Collection $released, User $claimedBy): self
    {
        $lost = $released
            ->map(fn (User $user) => "user #{$user->getKey()} (organization #{$user->organization_id})")
            ->implode(', ');

        return new self(
            "WhatsApp number {$whatsappNumber} was taken from another organization: {$lost} lost it to "
            ."user #{$claimedBy->getKey()} (organization #{$claimedBy->organization_id}). "
            .'The number is globally unique, so binding it releases whoever held it. Nobody on the losing side is '
            .'told — their assistant notices and commands simply stop. Check that this was a real change of hands '
            .'and not two organizations claiming the same handset.'
        );
    }
}
