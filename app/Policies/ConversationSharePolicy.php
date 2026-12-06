<?php

namespace App\Policies;

use App\Models\ConversationShare;
use App\Models\User;

/**
 * A link is its issuer's: nobody else revokes it, lists it or gets its token
 * back — not an administrator, not a support visit with writes unlocked. The
 * identity compared is the signed-in one, which a visit never changes.
 */
class ConversationSharePolicy
{
    public function delete(User $user, ConversationShare $share): bool
    {
        return $share->user_id === $user->id
            && $user->actsFor($share->organization_id);
    }
}
