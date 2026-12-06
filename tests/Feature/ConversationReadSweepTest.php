<?php

namespace Tests\Feature;

use App\Enums\CustomerKind;
use App\Enums\InteractionType;
use App\Enums\UsageFeature;
use App\Jobs\AnalyzeConversationHistory;
use App\Mail\ConversationSweepCeilingReached;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The sweep runs from the scheduler with no tenant, so every test here clears
 * it first: left standing, the policies would hide the other organizations and
 * the test would pass against one.
 */
class ConversationReadSweepTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const SWEEP = 'assistant:sweep-conversation-reads';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        config(['akop.usage.conversation_sweep_ceiling_usd' => 5.0, 'akop.ops_email' => 'ops@akop.test']);
    }

    public function test_it_reaches_every_organization_with_no_tenant_set(): void
    {
        [$first] = $this->quietCustomer();
        [$second] = $this->quietCustomer();

        $this->sweep();

        $this->assertSame(1, $this->rows($first, 'pending'));
        $this->assertSame(1, $this->rows($second, 'pending'));
        Queue::assertPushed(AnalyzeConversationHistory::class, 2);
    }

    public function test_a_dry_run_starts_nothing(): void
    {
        [$customer] = $this->quietCustomer();

        $this->sweep(['--dry-run' => true]);

        $this->assertSame(0, $this->rows($customer));
        Queue::assertNothingPushed();
    }

    /**
     * The case it exists for: too few messages to be read when they arrived,
     * and nothing coming after them.
     */
    public function test_one_old_message_is_read(): void
    {
        [$customer] = $this->quietCustomer(messages: 1);

        $this->sweep();

        $this->assertSame(1, $this->rows($customer, 'pending'));
    }

    public function test_a_message_from_today_waits_for_the_normal_trigger(): void
    {
        [$customer] = $this->quietCustomer(messages: 1, hoursAgo: 23);

        $this->sweep();

        $this->assertSame(0, $this->rows($customer));
    }

    public function test_what_a_read_already_covered_is_not_read_again(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        Tenancy::useId($organizationId);
        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Lido.', 'covered_through_id' => Interaction::where('customer_id', $customer->id)->max('id')],
        ]);

        $this->sweep();

        $this->assertSame(0, $this->rows($customer, 'pending'));
    }

    /**
     * `queueFor()` pushes a pending row's quiet window forward. Done on every
     * sweep, it would delay the read forever.
     */
    public function test_a_read_already_scheduled_is_left_exactly_as_it_was(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        Tenancy::useId($organizationId);
        $pending = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'pending']);
        $pending->forceFill(['updated_at' => now()->subMinutes(5)])->saveQuietly();
        $before = $pending->fresh()->updated_at->toDateTimeString();

        $this->sweep();

        Tenancy::useId($organizationId);
        $this->assertSame($before, $pending->fresh()->updated_at->toDateTimeString());
        Queue::assertNothingPushed();
    }

    public function test_a_read_abandoned_on_processing_does_not_block_it(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        Tenancy::useId($organizationId);
        $dead = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing']);
        $dead->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

        $this->sweep();

        Tenancy::useId($organizationId);
        $this->assertSame('failed', $dead->fresh()->status);
        $this->assertSame(1, $this->rows($customer, 'pending'));
    }

    public function test_a_conversation_that_keeps_failing_stops_being_paid_for(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        Tenancy::useId($organizationId);
        foreach (range(1, AnalyzeConversationHistory::FAILURES_BEFORE_THE_SWEEP_STOPS) as $ignored) {
            ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'failed']);
        }

        $this->sweep();

        Queue::assertNothingPushed();
    }

    public function test_one_failure_does_not_stop_it(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        Tenancy::useId($organizationId);
        ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'failed']);

        $this->sweep();

        $this->assertSame(1, $this->rows($customer, 'pending'));
    }

    public function test_the_limit_is_per_organization(): void
    {
        [$first, $organizationId] = $this->quietCustomer();
        $this->anotherQuietCustomer($organizationId, $first);
        [$other] = $this->quietCustomer();

        $this->sweep(['--limit' => 1]);

        Queue::assertPushed(AnalyzeConversationHistory::class, 2);
        $this->assertSame(1, $this->rows($other, 'pending'));
    }

    /**
     * Per organization, which is the whole point: one company's long history
     * must not use up the others'.
     */
    public function test_the_ceiling_stops_only_the_organization_that_reached_it(): void
    {
        [$spent, $spentOrganization] = $this->quietCustomer();
        [$other] = $this->quietCustomer();

        $this->usage($spentOrganization, 5_000_000);

        $this->sweep();

        $this->assertSame(0, $this->rows($spent));
        $this->assertSame(1, $this->rows($other, 'pending'));
    }

    /**
     * The sweep repeats every hour, and an alert that does too is one nobody
     * reads by the third day.
     */
    public function test_staff_are_told_once_per_organization_per_month(): void
    {
        [, $spent] = $this->quietCustomer();
        [, $alsoSpent] = $this->quietCustomer();
        $this->usage($spent, 5_000_000);
        $this->usage($alsoSpent, 6_500_000);

        $this->sweep();
        $this->sweep();

        Mail::assertQueued(ConversationSweepCeilingReached::class, 2);
        Mail::assertQueued(ConversationSweepCeilingReached::class, fn (ConversationSweepCeilingReached $mail) => $mail->organizationId === $alsoSpent
            && $mail->spent === '6,50'
            && $mail->hasTo('ops@akop.test'));

        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth());
        $this->usage($spent, 5_000_000);

        $this->sweep();

        Mail::assertQueued(ConversationSweepCeilingReached::class, 3);
    }

    public function test_a_dry_run_tells_nobody(): void
    {
        [, $spent] = $this->quietCustomer();
        $this->usage($spent, 5_000_000);

        $this->sweep(['--dry-run' => true]);

        Mail::assertNothingQueued();
    }

    public function test_below_the_ceiling_nobody_is_told(): void
    {
        [, $organizationId] = $this->quietCustomer();
        $this->usage($organizationId, 4_999_999);

        $this->sweep();

        Mail::assertNothingQueued();
    }

    public function test_the_alert_renders_in_portuguese(): void
    {
        $html = (new ConversationSweepCeilingReached(7, '5,10', '5,00', '11/2026', 'production'))->render();

        $this->assertStringContainsString('A organização <strong>7</strong> gastou', $html);
        $this->assertStringContainsString('US$ 5,10', $html);
    }

    public function test_spend_below_the_ceiling_does_not_stop_it(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        $this->usage($organizationId, 4_999_999);

        $this->sweep();

        $this->assertSame(1, $this->rows($customer, 'pending'));
    }

    public function test_an_experiment_and_last_month_do_not_count(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        $this->usage($organizationId, 9_000_000, ['experiment' => '20260101-000000-test']);
        $this->usage($organizationId, 9_000_000, ['occurred_at' => now()->subMonthNoOverflow()->startOfMonth()]);

        $this->sweep();

        $this->assertSame(1, $this->rows($customer, 'pending'));
    }

    public function test_a_colleague_thread_is_never_read(): void
    {
        [$customer, $organizationId] = $this->quietCustomer();

        Tenancy::useId($organizationId);
        Customer::whereKey($customer->id)->update(['kind' => CustomerKind::Colleague]);

        $this->sweep();

        Queue::assertNothingPushed();
    }

    public function test_it_leaves_no_tenant_behind(): void
    {
        $this->quietCustomer();

        $this->sweep();

        $this->assertNull(Tenancy::current());
    }

    // ---------------------------------------------------------------- helpers

    private function sweep(array $options = []): void
    {
        Tenancy::forget();

        $this->artisan(self::SWEEP, $options)->assertSuccessful();
    }

    /**
     * @return array{0: Customer, 1: int}
     */
    private function quietCustomer(int $messages = 3, int $hoursAgo = 25): array
    {
        $organizationId = Organization::factory()->create()->id;
        $owner = User::factory()->create(['organization_id' => $organizationId]);

        return [$this->customerIn($organizationId, $owner, $messages, $hoursAgo), $organizationId];
    }

    private function anotherQuietCustomer(int $organizationId, Customer $sibling): Customer
    {
        return $this->customerIn($organizationId, User::find($sibling->assigned_to), 3, 25);
    }

    private function customerIn(int $organizationId, User $owner, int $messages, int $hoursAgo): Customer
    {
        Tenancy::useId($organizationId);

        $customer = Customer::create(['name' => 'Fulano', 'assigned_to' => $owner->id, 'created_by' => $owner->id]);

        foreach (range(1, $messages) as $number) {
            Interaction::create([
                'customer_id' => $customer->id,
                'user_id' => $customer->assigned_to,
                'type' => InteractionType::WhatsApp,
                'content' => "Mensagem {$number}",
                'occurred_at' => now()->subHours($hoursAgo),
                'metadata' => ['direction' => 'in'],
            ])->forceFill(['created_at' => now()->subHours($hoursAgo)])->saveQuietly();
        }

        return $customer;
    }

    private function rows(Customer $customer, ?string $status = null): int
    {
        Tenancy::useId($customer->organization_id);

        return ConversationInsight::where('customer_id', $customer->id)
            ->when($status, fn ($query) => $query->where('status', $status))
            ->count();
    }

    private function usage(int $organizationId, int $micros, array $attributes = []): void
    {
        Tenancy::useId($organizationId);

        UsageEvent::create([
            'feature' => UsageFeature::ConversationInsight->value,
            'kind' => UsageFeature::ConversationInsight->kind()->value,
            'payer' => 'akop',
            'provider' => 'anthropic',
            'model' => 'claude-haiku-5-5',
            'units' => [],
            'cost_micros' => $micros,
            'currency' => 'USD',
            'price_version' => '2026-11-06',
            'occurred_at' => now(),
            ...$attributes,
        ]);
    }
}
