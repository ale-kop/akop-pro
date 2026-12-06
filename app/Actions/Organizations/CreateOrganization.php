<?php

namespace App\Actions\Organizations;

use App\Models\DealStage;
use App\Models\Organization;
use App\Support\Tenancy;
use Illuminate\Support\Str;

/**
 * Creates a sign-up's organization and enters it right away.
 *
 * Sign-up is the only moment an organization is born with no tenant — it *is*
 * the tenant. Since `organizations` is under RLS, the row has to belong to the
 * current tenant already at INSERT time: Eloquent inserts with `RETURNING id`,
 * and RETURNING also goes through the read policy, so not even a permissive
 * INSERT policy would save it.
 *
 * The way out is to invert the order: reserve the id from the sequence, enter
 * that tenant and only then insert the row — already inside it. No exception in
 * the policy, and the sequence gets no gaps because the reserved id is the one
 * used.
 */
class CreateOrganization
{
    public function handle(string $name): Organization
    {
        $organization = new Organization([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
        ]);

        if ($id = Tenancy::reserveOrganizationId()) {
            $organization->id = $id;
        }

        $organization->save();

        Tenancy::use($organization);

        $this->seedDealStages();

        return $organization;
    }

    /**
     * The board an organization starts with.
     *
     * Here rather than in a seeder, and not optional: a deal has to be filed on
     * a step, and an organization with no steps cannot open one at all —
     * `DealController` raises instead of writing a deal nothing would show.
     * Every organization is born here — the WhatsApp sign-up and `akop:setup`
     * both create through it — so this is the one place that covers all of
     * them.
     *
     * After `Tenancy::use()`, because `deal_stages` is under RLS and the INSERT
     * needs the tenant it belongs to already set.
     */
    private function seedDealStages(): void
    {
        foreach (DealStage::defaults() as $stage) {
            DealStage::create($stage);
        }
    }
}
