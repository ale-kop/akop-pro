<?php

namespace App\Actions\Organizations;

use App\Enums\UserRole;
use App\Models\OrganizationInvite;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Puts somebody on a team through the organization's join link.
 *
 * Reached only from the handset: `ENTRAR <code>` at the end of a sign-up
 * conversation, or `TROCAR` moving an existing person here. The caller binds
 * the handset right after, which is how the person signs in — there is no
 * address and no password at this point, and no mail to send.
 *
 * The role is hard-coded rather than carried by the invite. `UserRole::Admin`
 * manages the team, the organization and the connected numbers; a link that
 * could confer it would put all three behind a string forwarded in a group
 * chat. Promotion stays an explicit act on the team screen, by somebody who
 * already holds the role.
 *
 * **The link never moves anybody by itself.** A person who already has an
 * account is not joined here silently — that would take their customers'
 * visibility to another company on the strength of a tap. Changing
 * organization happens only through the confirmed move (`MoveToOrganization`).
 *
 * **The caller enters the tenant.** `organization_invites` is under RLS, so this
 * runs inside the invite's organization, entered by whoever resolved the code.
 */
class JoinOrganization
{
    public function handle(OrganizationInvite $invite, string $name): User
    {
        return DB::transaction(function () use ($invite, $name) {
            $member = User::create([
                'organization_id' => $invite->organization_id,
                'role' => UserRole::Salesperson->value,
                'name' => $name,
            ]);

            // Not `increment()`: the same statement has to stamp the timestamp,
            // and a link being used is the one signal an administrator has that
            // it is still circulating.
            $invite->forceFill([
                'join_count' => $invite->join_count + 1,
                'last_joined_at' => now(),
            ])->save();

            return $member;
        });
    }
}
