<?php

namespace Tests\Feature;

use App\Actions\Organizations\CreateOrganization;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The suite runs on PostgreSQL with a user subject to RLS, so the isolation here
 * is the real one: the sign-up contract (the organization is born and the tenant
 * enters it right away) is exactly what the policy requires to let the INSERT
 * through.
 */
class CreateOrganizationTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_creates_the_organization_and_enters_its_tenant(): void
    {
        Tenancy::forget();

        $organization = app(CreateOrganization::class)->handle('ACME Corp');

        $this->assertModelExists($organization);
        $this->assertSame('ACME Corp', $organization->name);
        $this->assertStringStartsWith('acme-corp-', $organization->slug);
        $this->assertSame($organization->id, Tenancy::current()?->id);
    }

    public function test_it_gives_each_signup_its_own_organization(): void
    {
        $first = app(CreateOrganization::class)->handle('ACME Corp');
        $second = app(CreateOrganization::class)->handle('ACME Corp');

        $this->assertNotSame($first->id, $second->id);
        $this->assertNotSame($first->slug, $second->slug);

        // Each one exists only inside its own tenant: the `organizations`
        // policy hides the other even in an unfiltered query.
        $this->assertSame([$second->id], Organization::pluck('id')->all());

        Tenancy::use($first);

        $this->assertSame([$first->id], Organization::pluck('id')->all());
    }
}
