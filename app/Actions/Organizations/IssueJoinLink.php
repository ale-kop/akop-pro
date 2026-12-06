<?php

namespace App\Actions\Organizations;

use App\Models\OrganizationInvite;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * Mints the organization's join link, retiring whatever it replaces.
 *
 * Rotation rather than expiry is the whole policy: the link is meant to sit in
 * a team's group chat indefinitely, so the answer to "it leaked" has to be an
 * action an administrator takes, not a date that arrives on its own. Which
 * means there is exactly one live code at a time — a second one would make
 * revoking the first feel like it did nothing.
 *
 * The old row is revoked rather than deleted, because "which link did this
 * person come in through" is a question asked after something has already gone
 * wrong, and by then the row it points at must still exist.
 */
class IssueJoinLink
{
    /**
     * Issues a fresh code, revoking the organization's current one.
     *
     * In a transaction because the two halves are one fact: a crash between
     * them leaves either two live codes (revoke failed) or none (create
     * failed), and the first is the one that matters — a revoked link that
     * still works is the failure this feature is judged on.
     */
    public function handle(): OrganizationInvite
    {
        return DB::transaction(function () {
            OrganizationInvite::live()->update(['revoked_at' => now()]);

            return OrganizationInvite::create([
                'organization_id' => Tenancy::current()?->id,
                'code' => $this->generateCode(),
                'created_by' => auth()->id(),
            ]);
        });
    }

    public function revoke(OrganizationInvite $invite): void
    {
        $invite->update(['revoked_at' => now()]);
    }

    /**
     * A code no other invite is using.
     *
     * The collision odds at 58 bits are negligible, but the check costs one
     * indexed query and the alternative is a unique-violation 500 on an
     * administrator's screen. Same trade `PairSellerNumber::generateCode()`
     * makes on a much smaller alphabet.
     *
     * `withoutGlobalScope` because uniqueness is global: the code resolves with
     * no tenant, so another organization holding it is exactly the collision
     * that matters, and the scope would hide it.
     */
    private function generateCode(): string
    {
        $last = strlen(OrganizationInvite::ALPHABET) - 1;

        do {
            $code = collect(range(1, OrganizationInvite::CODE_LENGTH))
                ->map(fn () => OrganizationInvite::ALPHABET[random_int(0, $last)])
                ->implode('');
        } while (OrganizationInvite::organizationIdFor($code) !== null);

        return $code;
    }
}
