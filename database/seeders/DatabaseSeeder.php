<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Entry point for `db:seed` and for `migrate:fresh --seed`.
 *
 * Without `WithoutModelEvents`, on purpose. The trait silences model events for
 * the whole seeding run — including in the seeders called from here — and it is
 * BelongsToOrganization's `creating` event that stamps `organization_id`. With it
 * back in place, every INSERT from AnalystDemoSeeder would reach the database
 * with no organization and RLS would refuse it.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(AnalystDemoSeeder::class);

        // Factories take their data from Faker, which is a dev dependency: the
        // deploy runs `composer install --no-dev` and the class does not exist in
        // production. The convenience user is for development only.
        if (app()->isProduction()) {
            return;
        }

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);
    }
}
