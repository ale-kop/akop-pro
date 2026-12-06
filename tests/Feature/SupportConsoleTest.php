<?php

namespace Tests\Feature;

use App\Enums\UsageFeature;
use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Models\User;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The support console: what every organization consumed, and what it cost.
 *
 * The screen exists to answer one question across all tenants, which is exactly
 * what RLS refuses — so the interesting assertions here are not about layout.
 * They are that a superadmin sees an organization they do not belong to (the
 * SECURITY DEFINER function working), that everybody else still sees a 404 (the
 * door working), and that the two payers are never added together (the reason
 * the column exists).
 */
class SupportConsoleTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.superadmin_domains' => ['akop.pro']]);
    }

    /**
     * The whole point. The support agent belongs to their own organization and
     * the global scope plus RLS would show them exactly that one — a plain
     * Eloquent query here returns a console with a single row and no error.
     */
    public function test_it_shows_an_organization_the_superadmin_does_not_belong_to(): void
    {
        $customer = $this->organizationNamed('Padaria do Zé');

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.index'))
            ->assertOk()
            ->assertSee('Padaria do Zé');

        // And the reader is still in their own tenant afterwards: the function
        // is a window, not a way out of the policy.
        $this->assertNotSame($customer->id, auth()->user()->organization_id);
    }

    /**
     * An organization that consumed nothing this month is a row, not an
     * absence — a customer who stopped using the product is the single most
     * useful thing this screen can show, and reading them as missing would
     * hide it.
     */
    public function test_an_organization_with_no_usage_still_appears(): void
    {
        $this->organizationNamed('Silenciosa Ltda');

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.index'))
            ->assertOk()
            ->assertSee('Silenciosa Ltda');
    }

    /**
     * Telling one organization from another before entering it: what it does,
     * in its own words, and who is inside. A member removed from the team is
     * not somebody inside — SoftDeletes has to survive the scope being dropped.
     */
    public function test_each_row_says_what_the_organization_does_and_who_is_in_it(): void
    {
        $organization = $this->organizationNamed('Padaria do Zé', [
            'business_description' => 'Pães artesanais e encomendas para eventos.',
        ]);

        User::factory()->create(['organization_id' => $organization->id, 'name' => 'Bruno Vendas', 'role' => UserRole::Salesperson]);
        User::factory()->create(['organization_id' => $organization->id, 'name' => 'Zé Dono', 'role' => UserRole::Admin]);
        User::factory()->create(['organization_id' => $organization->id, 'name' => 'Carla Saiu'])->delete();

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.index'))
            ->assertOk()
            ->assertSee('Pães artesanais e encomendas para eventos.')
            ->assertSee('2 pessoas')
            // Administrators first, whatever the alphabet says.
            ->assertSeeInOrder(['Zé Dono', 'Administrador', 'Bruno Vendas', 'Vendedor'])
            ->assertDontSee('Carla Saiu');
    }

    /**
     * The way in is on the list, not one click away behind a row that does not
     * look like a link — the password is still confirmed on the page it leads to.
     */
    public function test_each_row_links_to_entering_that_organization(): void
    {
        $organization = $this->organizationNamed('Entrável SA');

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.index'))
            ->assertOk()
            ->assertSee('Entrar como suporte')
            ->assertSee(route('superadmin.organizations.show', ['organizationId' => $organization->id, 'mes' => now()->format('Y-m')]).'#enter-support', false);

        $this->get(route('superadmin.organizations.show', ['organizationId' => $organization->id]))
            ->assertOk()
            ->assertSee('id="enter-support"', false);
    }

    /**
     * **The invariant the payer column exists for.** AKOP's money and the
     * organization's money are reported side by side and never added: 31,000
     * micros of AI and 8,000 of Meta traffic is `US$ 0,031` and `US$ 0,0080`,
     * never `US$ 0,039`.
     */
    public function test_it_never_adds_the_two_payers_together(): void
    {
        $organization = $this->organizationNamed('Duas Contas SA');

        $this->record($organization, UsageFeature::Briefing, 31_000);
        $this->record($organization, UsageFeature::CustomerMessage, 8_000);

        $this->actingAs($this->superadmin());

        $response = $this->get(route('superadmin.index'))->assertOk();

        $response->assertSee('US$ 0,0310');
        $response->assertSee('US$ 0,0080');
        $response->assertDontSee('US$ 0,0390');
    }

    /**
     * **The same invariant, one level down.** AKOP's own bill is in two
     * currencies — dollars to the model providers, reais to Meta for what the
     * assistant sends — and `31,000 + 35,000` of different currencies is not
     * 66,000 of either. They sit side by side on the same line.
     */
    public function test_it_never_adds_dollars_to_reais(): void
    {
        $organization = $this->organizationNamed('Duas Moedas SA');

        $this->record($organization, UsageFeature::Briefing, 31_000);
        $this->record($organization, UsageFeature::NoticeTemplate, 35_000, currency: 'BRL');

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.index'))
            ->assertOk()
            ->assertSee('US$ 0,0310')
            ->assertSee('R$ 0,0350')
            ->assertDontSee('0,0660');

        $this->get(route('superadmin.organizations.show', ['organizationId' => $organization->id]))
            ->assertOk()
            ->assertSee('US$ 0,0310')
            ->assertSee('R$ 0,0350')
            ->assertDontSee('0,0660');
    }

    /**
     * An unpriced call is measured but not costed. It must stay out of the sum
     * — a null read as zero under-reports the bill without saying so — and it
     * has to be visible where the total is read, not in a footnote.
     */
    public function test_unpriced_events_are_left_out_of_the_total_and_reported(): void
    {
        $organization = $this->organizationNamed('Sem Preço ME');

        $this->record($organization, UsageFeature::Briefing, 31_000);
        $this->record($organization, UsageFeature::Transcription, null);

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.index'))
            ->assertOk()
            ->assertSee('US$ 0,0310')
            ->assertSee('s/ preço');
    }

    /**
     * The month is a naive wall-clock range, matching how `occurred_at` is
     * written — and half-open, so the last second of the month belongs to it.
     */
    public function test_it_reports_only_the_month_asked_for(): void
    {
        $organization = $this->organizationNamed('Mês Passado SA');

        $this->record($organization, UsageFeature::Briefing, 31_000, now()->startOfMonth()->subDay());
        $this->record($organization, UsageFeature::Briefing, 7_000, now()->startOfMonth()->addMonth()->subSecond());

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.index'))
            ->assertOk()
            ->assertSee('US$ 0,0070')
            ->assertDontSee('US$ 0,0310');

        $this->get(route('superadmin.index', ['mes' => now()->subMonth()->format('Y-m')]))
            ->assertOk()
            ->assertSee('US$ 0,0310');
    }

    public function test_the_detail_breaks_the_spend_down_by_feature(): void
    {
        $organization = $this->organizationNamed('Detalhada SA');

        $this->record($organization, UsageFeature::Briefing, 31_000);
        $this->record($organization, UsageFeature::NoticeTemplate, 8_000);
        $this->record($organization, UsageFeature::CustomerMessage, 0);

        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.organizations.show', ['organizationId' => $organization->id]))
            ->assertOk()
            ->assertSee('Detalhada SA')
            ->assertSee(UsageFeature::Briefing->label())
            ->assertSee(UsageFeature::NoticeTemplate->label())
            ->assertSee(UsageFeature::CustomerMessage->label())
            // The two payers keep their own headings and their own totals.
            ->assertSee('Custo AKOP Pro')
            ->assertSee('Consumo da organização');
    }

    /**
     * The detail route takes a bare integer precisely because binding would run
     * under RLS — so it has to answer 404 for an id that is not an
     * organization, rather than rendering an empty page.
     */
    public function test_the_detail_of_an_unknown_organization_is_a_404(): void
    {
        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.organizations.show', ['organizationId' => 999_999]))
            ->assertNotFound();
    }

    /**
     * Every route in the group, not just the front door: a screen added behind
     * a closed door is only closed if the door covers it.
     */
    public function test_an_ordinary_user_reaches_neither_screen(): void
    {
        $organization = $this->organizationNamed('Alheia SA');

        $this->actingAs(User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'vendedor@empresa.example',
        ]));

        $this->get(route('superadmin.index'))->assertNotFound();

        $this->get(route('superadmin.organizations.show', ['organizationId' => $organization->id]))
            ->assertNotFound();
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * An organization that is not the reader's, with its own tenant entered
     * only long enough to write into it.
     */
    private function organizationNamed(string $name, array $attributes = []): Organization
    {
        $organization = Organization::factory()->create(['name' => $name, ...$attributes]);

        // The factory leaves itself inside the organization it just created,
        // deliberately. Leaving it there would let the console's assertions
        // pass from the tenant rather than from the function under test.
        Tenancy::forget();

        return $organization;
    }

    private function record(Organization $organization, UsageFeature $feature, ?int $costMicros, ?\DateTimeInterface $at = null, string $currency = 'USD'): void
    {
        Tenancy::useId($organization->id);

        UsageEvent::create([
            'organization_id' => $organization->id,
            'feature' => $feature,
            'kind' => $feature->kind(),
            'payer' => $feature->payer(),
            'cost_micros' => $costMicros,
            'currency' => $currency,
            'price_version' => 'test-prices',
            'occurred_at' => $at ?? now(),
        ]);

        Tenancy::forget();
    }

    private function superadmin(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'suporte@akop.pro',
        ]);

        $user->forceFill(['is_superadmin' => true])->save();

        return $user;
    }
}
