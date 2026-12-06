<?php

namespace Tests\Feature;

use App\Enums\DealStatus;
use App\Enums\DealValueSource;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The board an organization configures, and the outcome it does not.
 *
 * A stage's *name* is the organization's — "Fechado :)" is a legitimate way to
 * call the won step. What it *means* is the product's, and everything here
 * defends the seam between the two: a deal's `status` comes from its stage and
 * from nothing else, so a report asking what was won cannot be talked out of
 * its answer by somebody renaming a column on their board.
 */
class DealStageTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_a_new_organization_gets_the_default_ladder(): void
    {
        $user = $this->seller();

        $stages = DealStage::ordered()->get();

        $this->assertSame(
            ['Interesse', 'Negociando', 'Proposta enviada', 'Contrato', 'Sucesso', 'Não concretizado'],
            $stages->pluck('name')->all(),
        );

        // The three outcomes are covered, which is what `Deal::start()` and
        // both "marcar como" endpoints depend on being able to find.
        $this->assertNotNull(DealStage::firstFor(DealStatus::Open));
        $this->assertNotNull(DealStage::firstFor(DealStatus::Won));
        $this->assertNotNull(DealStage::firstFor(DealStatus::Lost));

        $this->assertSame($user->organization_id, $stages->first()->organization_id);
    }

    /**
     * The whole point of the seam. An organization may call its steps anything;
     * the outcome the deal carries comes from the stage's `status`.
     */
    public function test_the_stage_decides_the_status_and_the_caller_cannot(): void
    {
        $customer = $this->customer();
        $deal = Deal::start($customer, ['title' => 'Plano anual']);

        $this->assertSame(DealStatus::Open, $deal->status);
        $this->assertNull($deal->closed_at);

        $renamed = DealStage::firstFor(DealStatus::Won);
        $renamed->update(['name' => 'Fechado :)']);

        $deal->moveTo($renamed);

        $this->assertSame(DealStatus::Won, $deal->fresh()->status);
        $this->assertNotNull($deal->fresh()->closed_at);
    }

    /**
     * `status` and `stage_id` are out of `$fillable`, so the one writer cannot
     * be reached around. Same guard `users.is_superadmin` carries, and for the
     * same reason: a value settable from a form is a value a form will set.
     *
     * It *raises* here rather than dropping the attribute, because
     * `Model::shouldBeStrict()` is on outside production — which is the loud
     * half of the same guarantee. In production the attribute is discarded
     * silently instead; either way the column is not written, and the
     * assertion below is on the state, not only on the exception.
     */
    public function test_status_cannot_be_mass_assigned(): void
    {
        $customer = $this->customer();
        $deal = Deal::start($customer, ['title' => 'Plano anual']);

        try {
            $deal->update(['status' => DealStatus::Won, 'stage_id' => 999]);
            $this->fail('A non-fillable status was accepted.');
        } catch (MassAssignmentException) {
            // The point of the guard, made loud by strict mode.
        }

        $fresh = $deal->fresh();

        $this->assertSame(DealStatus::Open, $fresh->status);
        $this->assertNotSame(999, $fresh->stage_id);
    }

    /**
     * Reopening is one row, not two. A deal marked lost and picked back up has
     * to lose its `closed_at`, or every "fechados este mês" report counts it
     * forever.
     */
    public function test_reopening_a_closed_deal_clears_the_closing_date(): void
    {
        $customer = $this->customer();
        $deal = Deal::start($customer, ['title' => 'Plano anual'], DealStatus::Lost);

        $this->assertNotNull($deal->closed_at);

        $deal->moveTo(DealStage::firstFor(DealStatus::Open));

        $this->assertNull($deal->fresh()->closed_at);
    }

    /**
     * Staleness is measured from the step, not from the deal.
     *
     * A negotiation three months old that reached "Proposta enviada" yesterday
     * is not stale, and reading `opened_at` or `updated_at` would say it is —
     * which is the shape of alert that gets muted.
     */
    public function test_staleness_is_measured_from_the_step_the_deal_is_on(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 09:00:00'));

        $customer = $this->customer();
        $deal = Deal::start($customer, ['title' => 'Plano anual', 'opened_at' => now()->subMonths(3)]);

        $proposal = DealStage::where('name', 'Proposta enviada')->sole();

        $this->travelTo(Carbon::parse('2026-09-20 09:00:00'));
        $deal->moveTo($proposal);

        // Five days in a step whose patience is seven.
        $this->travelTo(Carbon::parse('2026-09-25 09:00:00'));
        $this->assertFalse($proposal->isStale($deal->fresh()));

        $this->travelTo(Carbon::parse('2026-09-29 09:00:00'));
        $this->assertTrue($proposal->isStale($deal->fresh()));

        // A closed step is never chased, which is a decision rather than a very
        // large number.
        $won = DealStage::firstFor(DealStatus::Won);
        $this->assertNull($won->stale_after_days);
        $this->assertFalse($won->isStale($deal->fresh()));
    }

    /**
     * A figure and where it came from are one fact, enforced below the
     * application so no second writer can split them.
     */
    public function test_the_database_refuses_a_value_with_no_source(): void
    {
        $customer = $this->customer();
        $deal = Deal::start($customer, ['title' => 'Plano anual']);

        $this->expectException(QueryException::class);

        Deal::withoutGlobalScopes()
            ->where('id', $deal->id)
            ->update(['value_cents' => 1_200_000]);
    }

    /**
     * An extracted number is a candidate, never the deal's value.
     *
     * "Eles me ofereceram por 12 mil" is the competitor's price. Summed into a
     * pipeline total it becomes revenue nobody sold.
     */
    public function test_only_a_stated_value_may_be_added_up(): void
    {
        $customer = $this->customer();
        $deal = Deal::start($customer, ['title' => 'Plano anual']);

        $deal->priceAt(1_200_000, DealValueSource::Extracted);
        $this->assertFalse($deal->hasStatedValue());

        $deal->priceAt(1_200_000, DealValueSource::Informed);
        $this->assertTrue($deal->hasStatedValue());
    }

    /**
     * A stage holding deals cannot be deleted out from under them.
     *
     * `restrictOnDelete` rather than `nullOnDelete`, because a deal filed on no
     * step appears on no board — a failure that reads as an empty column rather
     * than as an error. Refusing is a message somebody can act on.
     */
    public function test_a_stage_with_deals_on_it_cannot_be_deleted(): void
    {
        $customer = $this->customer();
        Deal::start($customer, ['title' => 'Plano anual']);

        $this->expectException(QueryException::class);

        DealStage::firstFor(DealStatus::Open)->delete();
    }

    /**
     * Each button on the customer screen says what it did. A response without
     * a message used to open a toast reading "Alerta" and nothing else.
     */
    public function test_the_deal_endpoints_say_what_they_did(): void
    {
        $customer = $this->customer();
        $this->actingAs(User::findOrFail($customer->assigned_to));

        $this->postJson(route('customers.deals.store', $customer), ['title' => 'Plano anual'])
            ->assertOk()
            ->assertJsonPath('message', 'Negócio criado.');

        $deal = Deal::sole();

        $this->patchJson(route('customers.deals.mark-won', [$customer, $deal]))
            ->assertOk()
            ->assertJsonPath('message', 'Negócio marcado como ganho.');

        $this->patchJson(route('customers.deals.mark-lost', [$customer, $deal]))
            ->assertOk()
            ->assertJsonPath('message', 'Negócio marcado como perdido.');
    }

    // ---------------------------------------------------------------- helpers

    private function seller(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function customer(): Customer
    {
        $seller = $this->seller();

        return Customer::create([
            'name' => 'Marina Alves',
            'assigned_to' => $seller->id,
            'created_by' => $seller->id,
        ]);
    }
}
