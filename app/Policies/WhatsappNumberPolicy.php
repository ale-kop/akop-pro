<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Seeing the organization's numbers, and nothing more.
 *
 * There is deliberately no `update`: no person chooses a line's owner. Its
 * owner reads every message that comes through it
 * (`Interaction::textVisibleTo()`), so the owner is whoever pairs the handset
 * (`PairSellerNumber::bind()`), never somebody an administrator or a manager
 * picked — themselves included.
 */
class WhatsappNumberPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [UserRole::Admin, UserRole::Manager], true);
    }
}
