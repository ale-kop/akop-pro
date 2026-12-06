<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class UserPolicy
{
    public function view(User $authUser, User $user): bool
    {
        return $authUser->is($user);
    }

    /**
     * Still only your own profile: managing the team is a different permission
     * (`manage`), so an admin does not inherit editing someone else's profile as
     * a bonus.
     */
    public function update(User $authUser, User $user): bool
    {
        return $authUser->is($user);
    }

    /**
     * View the organization's team.
     */
    public function viewAny(User $authUser): bool
    {
        return in_array($authUser->role, [UserRole::Admin, UserRole::Manager], true);
    }

    public function create(User $authUser): bool
    {
        return $authUser->role === UserRole::Admin;
    }

    /**
     * Change a member's role or remove them from the organization.
     *
     * The tenant is already guaranteed by the global scope, but the explicit
     * check avoids depending on that in a route that receives the id through the
     * URL.
     */
    public function manage(User $authUser, User $member): bool
    {
        return $authUser->role === UserRole::Admin
            && $authUser->actsFor($member->organization_id);
    }

    /**
     * Leaving the organization on your own is not removal — that is a different
     * flow. And an admin who removes themselves can leave the organization with
     * nobody to manage it.
     */
    public function delete(User $authUser, User $member): bool
    {
        return $this->manage($authUser, $member) && ! $authUser->is($member);
    }
}
