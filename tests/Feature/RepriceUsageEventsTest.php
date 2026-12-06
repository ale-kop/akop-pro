<?php

namespace Tests\Feature;

use App\Enums\UsageFeature;
use App\Enums\UsageKind;
use App\Enums\UsagePayer;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Recovering the cost of calls that were written without one.
 *
 * `units` is kept whether or not a model could be priced, exactly so this is
 * possible — and this is the first time it was needed: the provider answers
 * with a dated snapshot of the model we asked for, the lookup missed, and every
 * call on the automatic path landed unpriced.
 *
 * **Every test here calls `Tenancy::forget()` before invoking the command**, and
 * that line is the whole point of the file. The first version of this suite did
 * not: the fixture helper left a tenant entered, so the command ran inside one
 * and passed, while in production — a CLI run, no tenant, `usage_events` under
 * RLS — the policy matched nothing and it reported "0 events priced" against a
 * database full of them. Green for the reason CLAUDE.md names: a command tested
 * with a tenant already set is a command tested in a state the scheduler never
 * reaches.
 */
class RepriceUsageEventsTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_prices_what_the_provider_named_with_a_date(): void
    {
        $event = $this->event('claude-haiku-4-5-20251001', ['input_tokens' => 1_000, 'output_tokens' => 100]);

        Tenancy::forget();

        $this->artisan('akop:reprice-usage')->assertExitCode(0);

        Tenancy::useId($event->organization_id);

        // 1.000 × $1/MTok + 100 × $5/MTok = 1.500 micros.
        $this->assertSame(1_500, UsageEvent::sole()->cost_micros);
    }

    /**
     * A figure already recorded is never re-derived.
     *
     * Cost is frozen at write time under the `price_version` the row carries,
     * and recomputing it against today's table is the silent restatement of
     * history that freezing exists to prevent — nobody could then tell a usage
     * change from a price change.
     */
    public function test_it_never_touches_a_cost_that_was_already_recorded(): void
    {
        $event = $this->event('claude-haiku-4-5-20251001', ['input_tokens' => 1_000, 'output_tokens' => 100]);
        $event->forceFill(['cost_micros' => 999])->save();

        Tenancy::forget();

        $this->artisan('akop:reprice-usage');

        Tenancy::useId($event->organization_id);

        $this->assertSame(999, $event->fresh()->cost_micros);
    }

    /**
     * Unpriced is not free, and a model with no row stays that way.
     *
     * `cost_micros` null means "we do not know what this cost", which is a
     * different fact from "this cost nothing" — so a model nobody has priced is
     * left alone rather than being written as zero, and `SUM()` skipping it is
     * the correct under-report. The obvious way to break this rule is a
     * fallback that prices an unknown model off the nearest known one.
     */
    public function test_a_model_with_no_price_stays_unpriced(): void
    {
        $event = $this->event('gpt-5-nano', ['input_tokens' => 1_000, 'output_tokens' => 100]);

        Tenancy::forget();

        $this->artisan('akop:reprice-usage')
            ->expectsOutputToContain('1 continuam sem preço')
            ->assertExitCode(0);

        Tenancy::useId($event->organization_id);

        $this->assertNull(UsageEvent::sole()->cost_micros);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $event = $this->event('claude-haiku-4-5-20251001', ['input_tokens' => 1_000, 'output_tokens' => 100]);

        Tenancy::forget();

        $this->artisan('akop:reprice-usage --dry-run')
            ->expectsOutputToContain('1 evento(s) seriam precificados');

        Tenancy::useId($event->organization_id);

        $this->assertNull(UsageEvent::sole()->cost_micros);
    }

    /**
     * @param  array<string, int>  $units
     */
    private function event(string $model, array $units): UsageEvent
    {
        $organization = Organization::factory()->create();

        Tenancy::useId($organization->id);

        return UsageEvent::create([
            'invocation_id' => 'inv-'.uniqid(),
            'feature' => UsageFeature::PendingRequest,
            'kind' => UsageKind::AiCall,
            'payer' => UsagePayer::Akop,
            'provider' => 'anthropic',
            'model' => $model,
            'units' => $units,
            'cost_micros' => null,
            'price_version' => config('akop.usage.version'),
            'occurred_at' => now(),
        ]);
    }
}
