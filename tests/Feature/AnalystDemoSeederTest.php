<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\User;
use Database\Seeders\AnalystDemoSeeder;
use Database\Seeders\DatabaseSeeder;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The App Review demo dataset is born from `migrate:fresh --seed`, which runs in
 * production — where there is no Faker and where RLS refuses an INSERT with no
 * organization. Both of those have broken this seeder before.
 *
 * The assertions count rows inside the tenant the seeder left current. There is
 * no looking the organization up afterwards through the migrations connection,
 * as the seeder itself does: that connection does not take part in the test's
 * transaction and sees nothing written here. For the same reason, idempotency
 * and the refusal of an e-mail from another organization are left out — both
 * depend on that read. Both were verified by hand, with repeated runs.
 */
class AnalystDemoSeederTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * In production `DatabaseSeeder` must not touch a factory: the deploy runs
     * `composer install --no-dev` and Faker does not exist there. Forcing the
     * environment covers that branch and, as a bonus, keeps the tenant on the
     * demo organization — the factory would create one of its own and take the
     * tenant with it.
     */
    public function test_the_default_seeder_creates_the_demo_base_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        // `$this->seed()` does not pass `--force`, and in production db:seed
        // asks for confirmation and gives up silently — the test would end up
        // measuring an empty database.
        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);

        $this->assertSame(3, User::count());
        $this->assertSame(5, Company::count());
        $this->assertSame(14, Customer::count());
        $this->assertSame(43, Interaction::count());
    }

    /**
     * `WithoutModelEvents` on DatabaseSeeder would silence
     * BelongsToOrganization's `creating` for the seeders called from it: the rows
     * would arrive with no `organization_id` and RLS would refuse every INSERT.
     * Counting inside the tenant is what proves the stamping.
     */
    public function test_every_seeded_row_belongs_to_the_demo_organization(): void
    {
        $this->seed(AnalystDemoSeeder::class);

        $this->assertSame(14, Customer::count());
        $this->assertSame(43, Interaction::count());
    }

    /**
     * The customer list shows the deal's step, interaction count and owner. If
     * all three come out identical on every row, the dataset gives away that it
     * is fabricated — and "seems to exist only for the review" fails App Review.
     *
     * The step moved off the customer and onto the negotiation, so the variety
     * that matters moved with it. Not every contact has a deal, deliberately: a
     * base where everybody is mid-purchase is its own kind of tell.
     */
    public function test_the_demo_base_is_varied_enough_to_look_real(): void
    {
        $this->seed(AnalystDemoSeeder::class);

        $this->assertGreaterThanOrEqual(4, Deal::distinct()->count('stage_id'));
        $this->assertGreaterThanOrEqual(1, Customer::doesntHave('deals')->count());
        $this->assertGreaterThanOrEqual(4, Customer::distinct()->count('source'));
        $this->assertSame(3, Customer::distinct()->count('assigned_to'));
    }
}
