<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;

class OrganizationPolicy
{
    public function view(User $user, Organization $organization): bool
    {
        return $user->actsFor($organization->id);
    }

    public function update(User $user, Organization $organization): bool
    {
        return $user->role === UserRole::Admin
            && $user->actsFor($organization->id);
    }
}
