<?php

namespace Database\Factories;

use App\Models\DealStage;
use App\Models\Organization;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
        ];
    }

    /**
     * The same inversion as CreateOrganization, for the same reason: under RLS
     * the row has to be born inside the tenant, so the id is reserved and entered
     * before the INSERT. `afterMaking` runs while the model is still in memory.
     *
     * The side effect is deliberate: creating an organization leaves the factory
     * inside it, and that is why `User::factory()` — which resolves
     * `Organization::factory()` first — manages to write right afterwards.
     */
    public function configure(): static
    {
        return $this
            ->afterMaking(function (Organization $organization) {
                if ($id = Tenancy::reserveOrganizationId()) {
                    $organization->id = $id;
                }
            })
            // reserveOrganizationId only touches the PostgreSQL session; this
            // is the binding the BelongsToOrganization global scope reads.
            ->afterCreating(function (Organization $organization) {
                Tenancy::use($organization);

                // The board, exactly as `CreateOrganization` gives it to a real
                // sign-up. Not optional decoration: a deal has to be filed on a
                // step, so an organization without them cannot open one at all
                // — and a test organization that cannot do what every real one
                // can is a test that passes against a state production never
                // reaches. Written after `Tenancy::use()`, because
                // `deal_stages` is under RLS like everything else.
                foreach (DealStage::defaults() as $stage) {
                    DealStage::create($stage);
                }
            });
    }
}
