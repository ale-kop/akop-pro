<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;

/**
 * The organization's companies.
 *
 * Org-wide, the same as `CustomerPolicy` and for the same reason: a colleague's
 * account is visible, because that is what a shared pipeline means. A company
 * is shared context rather than somebody's own record — two salespeople calling
 * on the same client are the normal case, not the exception — so there is no
 * owner column here to check and no per-user narrowing to write.
 *
 * Every method is `actsFor`, never a comparison against `$user->organization_id`.
 * The tenant is already guaranteed twice over by the global scope and the RLS
 * policy; what the explicit check adds is that a support agent inside an
 * organization is answered like anybody else in it, which a bare comparison
 * would refuse.
 */
class CompanyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->organization_id !== null || $user->isSuperadmin();
    }

    public function view(User $user, Company $company): bool
    {
        return $user->actsFor($company->organization_id);
    }

    /**
     * Anybody in the organization may add one.
     *
     * A company is a label on the pipeline, not a permission: gating it behind
     * an administrator means a salesperson on a call types the name into the
     * notes instead, and the column goes back to being one nothing writes.
     */
    public function create(User $user): bool
    {
        return $user->organization_id !== null || $user->isSuperadmin();
    }

    public function update(User $user, Company $company): bool
    {
        return $user->actsFor($company->organization_id);
    }

    public function delete(User $user, Company $company): bool
    {
        return $user->actsFor($company->organization_id);
    }
}
