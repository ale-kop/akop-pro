<?php

namespace Tests\Feature;

use App\Enums\DealValueSource;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\User;
use App\Support\Customers\OpenDeals;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The one line about a customer that no model wrote.
 *
 * It is read straight out of `deals` on every surface that says anything about
 * a customer — the screen, the list panel, the assistant's reply — so unlike
 * the standing record and the recommendation it cannot be out of date. What it
 * has to get right is which figures may be shown and how to say "more than
 * one", neither of which `Customer::soleOpenDeal()` can express.
 */
class OpenDealsTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_nothing_open_has_nothing_to_say(): void
    {
        $customer = $this->customer();

        $this->assertNull(OpenDeals::for($customer)->label());
    }

    public function test_one_open_deal_is_named_with_its_stage(): void
    {
        $customer = $this->customer();
        $deal = $this->deal($customer, 'Migração ERP Totvs');

        $label = OpenDeals::for($customer)->label();

        $this->assertStringContainsString('Migração ERP Totvs', $label);
        $this->assertStringContainsString($deal->fresh()->stage->name, $label);
    }

    /**
     * A figure a model read out of a message is not shown.
     *
     * "Eles me ofereceram por 12 mil" is the competitor's price, and
     * `DealValueSource::Extracted` exists to keep it out of anything that adds
     * up — `DashboardOverviewService` already refuses to sum it. The argument
     * is stronger on a line that sits under the customer's name and is read in
     * a glance on the way into a call: the pipeline list can afford to print
     * `R$ 45k?` and invite a correction, this cannot.
     */
    public function test_a_value_nobody_stated_is_left_out(): void
    {
        $customer = $this->customer();
        $this->deal($customer, 'Migração ERP Totvs')->priceAt(4_500_000, DealValueSource::Extracted);

        $this->assertStringNotContainsString('45.000', OpenDeals::for($customer)->label());
    }

    public function test_a_value_somebody_stated_is_shown(): void
    {
        $customer = $this->customer();
        $this->deal($customer, 'Migração ERP Totvs')->priceAt(4_500_000, DealValueSource::Informed);

        $this->assertStringContainsString('R$ 45.000', OpenDeals::for($customer)->label());
    }

    /**
     * The case that needed a class of its own.
     *
     * `Customer::soleOpenDeal()` is `limit(2)` and returns null for both "none"
     * and "more than one" — right for a prompt that wants one deal or nothing,
     * and unable to say "three". The header used to render `latestOpenDeal`'s
     * stage here, which named one of them with nothing saying which.
     */
    public function test_several_open_deals_are_counted_rather_than_picked_from(): void
    {
        $customer = $this->customer();
        $this->deal($customer, 'Migração ERP Totvs');
        $this->deal($customer, 'Suporte 24h');
        $this->deal($customer, 'Treinamento');

        $this->assertSame('3 negócios em aberto', OpenDeals::for($customer)->label());
        $this->assertNull($customer->soleOpenDeal());
    }

    private function customer(): Customer
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        Tenancy::useId($user->organization_id);

        return Customer::create([
            'name' => 'Marcos Aurélio Pinto',
            'assigned_to' => $user->id,
            'created_by' => $user->id,
        ]);
    }

    private function deal(Customer $customer, string $title): Deal
    {
        // `start()` and not `create()`: it is the only thing that sets a stage,
        // which `status` and `stage_id` being absent from `$fillable` makes
        // deliberate. A deal built past it has no stage and no status, which is
        // a state the application cannot produce.
        return Deal::start($customer, [
            'organization_id' => $customer->organization_id,
            'user_id' => $customer->assigned_to,
            'title' => $title,
        ]);
    }
}
