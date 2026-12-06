<?php

namespace Tests\Feature;

use App\Enums\UsageFeature;
use App\Enums\UsageKind;
use App\Enums\UsagePayer;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What each organization's AI calls cost.
 *
 * The events are dispatched directly rather than driven through a faked agent
 * on purpose: `laravel/ai`'s fake gateway returns `new Usage` — every token
 * count zero — so a test written against it would assert that everything is
 * free and stay green no matter what the arithmetic did. The fake still proves
 * the *wiring* (which feature, which organization), and there is a test for
 * that below.
 */
class AiUsageMeterTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Pinned rather than read from config, for the same reason the
        // assistant's number is pinned elsewhere: a price change should break
        // the price table's own test, not every test that happens to mention
        // money.
        config([
            'akop.usage.version' => 'test-prices',
            'akop.usage.ai_prices' => [
                'claude-sonnet-5' => [
                    'input' => 2.00,
                    'output' => 10.00,
                    'cache_write_5m' => 2.50,
                    'cache_write_1h' => 4.00,
                    'cache_read' => 0.20,
                ],
            ],
        ]);
    }

    public function test_it_records_an_ai_call_against_the_current_organization(): void
    {
        $user = $this->signIn();

        Measured::as(UsageFeature::Briefing, fn () => $this->dispatchCall(
            usage: new TextUsage(inputTokens: 8_000, outputTokens: 1_500),
        ));

        $event = UsageEvent::sole();

        $this->assertSame($user->organization_id, $event->organization_id);
        $this->assertSame(UsageFeature::Briefing, $event->feature);
        $this->assertSame(UsageKind::AiCall, $event->kind);
        $this->assertSame(UsagePayer::Akop, $event->payer);
        $this->assertSame('claude-sonnet-5', $event->model);
        $this->assertSame('test-prices', $event->price_version);
        $this->assertSame('USD', $event->currency);
        $this->assertSame(8_000, $event->units['input_tokens']);
        $this->assertSame(1_500, $event->units['output_tokens']);
    }

    /**
     * The arithmetic, in the unit the column is stored in.
     *
     * Micro-dollars make it exact: a price quoted per million tokens times a
     * token count *is* the cost in micros. 8,000 input at $2/MTok = 16,000
     * micros, 1,500 output at $10/MTok = 15,000 — $0.031 for one call.
     *
     * @param  array{0:int,1:int,2:int,3:int}  $tokens  input, output, cache write, cache read
     */
    #[DataProvider('costs')]
    public function test_it_prices_a_call_in_micro_dollars(array $tokens, int $expected): void
    {
        $this->signIn();

        Measured::as(UsageFeature::Briefing, fn () => $this->dispatchCall(
            usage: new TextUsage(
                // The SDK reports the input as a total, cache included.
                inputTokens: $tokens[0] + $tokens[2] + $tokens[3],
                outputTokens: $tokens[1],
                cacheWriteInputTokens: $tokens[2],
                cacheReadInputTokens: $tokens[3],
            ),
        ));

        $this->assertSame($expected, UsageEvent::sole()->cost_micros);
    }

    /**
     * @return array<string, array{0: array{0:int,1:int,2:int,3:int}, 1: int}>
     */
    public static function costs(): array
    {
        return [
            'one long call' => [[8_000, 1_500, 0, 0], 31_000],
            'the cheapest call there is' => [[500, 50, 0, 0], 1_500],
            'cache read is a tenth of the input price' => [[0, 0, 0, 10_000], 2_000],
            'cache write is a quarter more' => [[0, 0, 10_000, 0], 25_000],
            'nothing consumed costs nothing' => [[0, 0, 0, 0], 0],
        ];
    }

    /**
     * Thinking tokens are billed as output and are already counted inside
     * `outputTokens` — pricing them again would bill the same tokens twice.
     */
    public function test_it_does_not_bill_reasoning_tokens_twice(): void
    {
        $this->signIn();

        Measured::as(UsageFeature::Briefing, fn () => $this->dispatchCall(
            usage: new TextUsage(outputTokens: 1_000, reasoningTokens: 800),
        ));

        $this->assertSame(10_000, UsageEvent::sole()->cost_micros);
    }

    /**
     * "We do not know what this cost" is not "this was free". A model with no
     * published price here keeps its tokens and gets a null cost, which SUM()
     * skips instead of quietly reporting zero.
     */
    public function test_a_model_with_no_price_is_recorded_unpriced(): void
    {
        $this->signIn();

        Measured::as(UsageFeature::Briefing, fn () => $this->dispatchCall(
            usage: new TextUsage(inputTokens: 8_000, outputTokens: 1_500),
            model: 'claude-modelo-que-nao-existe',
        ));

        $event = UsageEvent::sole();

        $this->assertNull($event->cost_micros);
        $this->assertSame(8_000, $event->units['input_tokens']);
    }

    /**
     * The provider's own call id is the idempotency key: a listener that runs
     * twice for one call must not bill it twice.
     */
    public function test_the_same_call_is_never_billed_twice(): void
    {
        $this->signIn();

        Measured::as(UsageFeature::Briefing, function () {
            $this->dispatchCall(new TextUsage(inputTokens: 1_000), invocationId: 'inv-1');
            $this->dispatchCall(new TextUsage(inputTokens: 1_000), invocationId: 'inv-1');
        });

        $this->assertSame(1, UsageEvent::count());
    }

    /**
     * The mirror, and the one that matters for the bill: a job that fails after
     * the model answered and is retried makes a *second* call, with its own id.
     * That is real money and has to be counted.
     */
    public function test_a_retried_job_is_billed_for_both_calls(): void
    {
        $this->signIn();

        Measured::as(UsageFeature::Briefing, function () {
            $this->dispatchCall(new TextUsage(inputTokens: 1_000), invocationId: 'inv-1');
            $this->dispatchCall(new TextUsage(inputTokens: 1_000), invocationId: 'inv-2');
        });

        $this->assertSame(2, UsageEvent::count());
        $this->assertSame(4_000, (int) UsageEvent::sum('cost_micros'));
    }

    /**
     * Both are the same bug — money spent with nothing to attribute it to — and
     * both are silent, so both are logged. No tenant would be rejected by the
     * RLS policy anyway; no feature means a service called the model without
     * `Measured::as()`.
     *
     * @param  bool  $withTenant  whether an organization is entered
     * @param  bool  $withFeature  whether the call is wrapped in Measured::as()
     */
    #[DataProvider('unattributableCalls')]
    public function test_a_call_it_cannot_attribute_is_logged_and_not_recorded(bool $withTenant, bool $withFeature): void
    {
        Log::spy();

        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $withTenant ? Tenancy::useId($user->organization_id) : Tenancy::forget();

        $call = fn () => $this->dispatchCall(new TextUsage(inputTokens: 1_000));

        $withFeature ? Measured::as(UsageFeature::Briefing, $call) : $call();

        Tenancy::useId($user->organization_id);

        $this->assertSame(0, UsageEvent::count());
        Log::shouldHaveReceived('warning')->with('AI call not metered', \Mockery::any())->once();
    }

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function unattributableCalls(): array
    {
        return [
            'no tenant' => [false, true],
            'no feature' => [true, false],
        ];
    }

    /**
     * **The invariant that outranks the meter itself.** A listener that throws
     * propagates out of the event dispatcher and into the middle of
     * `$agent->prompt(...)` — a broken meter would take the reading down with
     * it. A schema that drifted, a disk that filled: a log line, never an
     * outage.
     */
    public function test_a_broken_meter_never_breaks_the_call_it_measures(): void
    {
        $this->signIn();

        // A failure the write can genuinely hit rather than a contrived one:
        // `model` is whatever the provider reported, and a value past the
        // column's 255 characters is rejected by PostgreSQL outright. Dropping
        // the table would not do — the application user does not own it, which
        // is the RLS arrangement working.
        Measured::as(UsageFeature::Briefing, fn () => $this->dispatchCall(
            usage: new TextUsage(inputTokens: 1_000),
            model: str_repeat('modelo-absurdamente-longo-', 20),
        ));

        // Reaching this line *is* the assertion: the write blew up inside the
        // listener and the dispatch returned anyway. Nothing was recorded, and
        // the reading that triggered it would have completed normally.
        $this->assertSame(0, UsageEvent::count());
    }

    /**
     * The feature is scoped to the call, not set and left behind. A queue
     * worker is long-lived, and a leaked value would attribute the next job's
     * calls to whatever the last one was measuring — money landing on a real
     * feature, only the wrong one.
     */
    public function test_the_feature_does_not_leak_past_the_call(): void
    {
        $this->assertNull(Measured::current());

        Measured::as(UsageFeature::Briefing, function () {
            $this->assertSame(UsageFeature::Briefing, Measured::current());

            Measured::as(UsageFeature::Recommendation, fn () => $this->assertSame(UsageFeature::Recommendation, Measured::current()));

            $this->assertSame(UsageFeature::Briefing, Measured::current());
        });

        $this->assertNull(Measured::current());
    }

    /**
     * Restored even when the call blows up — a failed generation still has to
     * leave the context clean for the next job on the worker.
     */
    public function test_the_feature_is_restored_when_the_call_throws(): void
    {
        try {
            Measured::as(UsageFeature::Briefing, fn () => throw new \RuntimeException('modelo fora do ar'));
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertNull(Measured::current());
    }

    private function dispatchCall(
        TextUsage $usage,
        string $model = 'claude-sonnet-5',
        ?string $invocationId = null,
    ): void {
        $invocationId ??= 'inv-'.uniqid();

        // A stub, not a real prompt: the meter reads the *response* — tokens,
        // model, invocation id — and never the prompt itself. Building one
        // would assert a coupling that does not exist (and would put a
        // customer's conversation into a test fixture for no reason).
        event(new AgentPrompted(
            $invocationId,
            $this->createStub(AgentPrompt::class),
            new AgentResponse($invocationId, 'resposta', $usage, new Meta('anthropic', $model)),
        ));
    }

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);
        Tenancy::useId($user->organization_id);

        return $user;
    }
}
