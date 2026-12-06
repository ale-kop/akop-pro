<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\CustomerKind;
use App\Enums\InteractionType;
use App\Enums\UsageFeature;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\ConversationInsightService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Part A of README.md, "One section about the customer": once a week,
 * every customer that moved since its last rebuild is read from scratch, so a
 * wrong sentence in the rolling read lives a week at most.
 *
 * The command runs from the scheduler with no tenant, so each run clears it
 * first, as `ConversationReadSweepTest` does.
 */
class ConversationReadRebuildTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const REBUILD = 'assistant:rebuild-conversation-reads';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['akop.usage.conversation_sweep_ceiling_usd' => 5.0]);
    }

    /**
     * Every row written before the column read `false`, which is what makes
     * the first Sunday after the deploy rebuild everybody who has a read.
     */
    public function test_a_customer_never_rebuilt_is_rebuilt_in_every_organization(): void
    {
        $first = $this->readCustomer();
        $second = $this->readCustomer();

        $this->rebuild();

        $this->assertTrue($this->rebuiltRow($first)?->from_scratch);
        $this->assertTrue($this->rebuiltRow($second)?->from_scratch);
        Queue::assertPushed(AnalyzeConversationHistory::class, fn (AnalyzeConversationHistory $job) => $job->fresh);
        Queue::assertPushed(AnalyzeConversationHistory::class, 2);
    }

    public function test_a_customer_with_no_finished_read_is_left_to_the_ordinary_triggers(): void
    {
        $customer = $this->customer();
        $this->message($customer, daysAgo: 1);

        $this->rebuild();

        Queue::assertNothingPushed();
    }

    public function test_a_rebuild_within_the_week_is_not_redone(): void
    {
        $customer = $this->readCustomer();
        $this->rebuiltAt($customer, daysAgo: 5);
        $this->message($customer, daysAgo: 1);

        $this->rebuild();

        Queue::assertNothingPushed();
    }

    /**
     * The roast's repro (2026-11-12): the run writes its rows seconds after
     * the schedule, so with a weekly run and a seven-day cutoff, next week's
     * run found them seconds short and skipped every customer it had rebuilt.
     * Daily, with the cutoff a day short, the week holds at the edge.
     */
    public function test_a_rebuild_written_seconds_after_the_run_is_due_a_week_later(): void
    {
        $this->travelTo(now()->startOfWeek()->setTime(3, 0, 5));
        $customer = $this->readCustomer(messagesDaysAgo: 20);
        $this->rebuiltAt($customer, daysAgo: 0);
        $this->message($customer, daysAgo: -1);

        $this->travelTo(now()->addDays(6)->setTime(3, 0, 0));
        $this->rebuild();
        Queue::assertNothingPushed();

        $this->travelTo(now()->addDay()->setTime(3, 0, 0));
        $this->rebuild();
        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    /** A failed rebuild is not maintenance done: the next day tries again. */
    public function test_a_failed_rebuild_is_tried_again_the_next_day(): void
    {
        $customer = $this->readCustomer();
        $this->rebuiltAt($customer, daysAgo: 1, status: 'failed');

        $this->rebuild();

        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    /**
     * …but a conversation the model cannot read is not paid for every day:
     * three failures in a row and the rebuild stops for that customer, until a
     * read from scratch succeeds again.
     */
    public function test_three_failed_rebuilds_in_a_row_stop_it_until_one_succeeds(): void
    {
        $customer = $this->readCustomer();
        foreach ([3, 2, 1] as $daysAgo) {
            $this->rebuiltAt($customer, daysAgo: $daysAgo, status: 'failed');
        }

        $this->rebuild();
        Queue::assertNothingPushed();

        $this->rebuiltAt($customer, daysAgo: 8);
        $this->travel(1)->minutes();
        $this->message($customer, daysAgo: 0);
        $this->rebuild();
        Queue::assertNothingPushed();
    }

    /**
     * A pending row is a read some message asked for. The rebuild takes none
     * over, so stopping for the budget can never take that read with it.
     */
    public function test_a_read_some_message_already_scheduled_is_left_alone_until_tomorrow(): void
    {
        $customer = $this->readCustomer();

        Tenancy::useId($customer->organization_id);
        $pending = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'pending']);

        $this->rebuild();

        Tenancy::useId($customer->organization_id);
        $this->assertFalse($pending->fresh()->from_scratch);
        Queue::assertNothingPushed();
    }

    /**
     * The roast's repro: the budget was read once, before queueing the batch,
     * so every job queued and every continuation spent past the ceiling. Each
     * job of a rebuild now checks before it reads.
     */
    public function test_a_queued_rebuild_stops_when_the_ceiling_is_reached_before_it_runs(): void
    {
        $customer = $this->readCustomer();
        $this->rebuild();
        $job = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        Tenancy::useId($customer->organization_id);
        $this->assertTrue(ConversationInsight::findOrFail($job->insightId)->budgeted);

        $this->spend($customer->organization_id, 5_000_000);
        TunedAgent::fake([]);

        Tenancy::forget();
        $job->handle(app(ConversationInsightService::class));

        TunedAgent::assertNeverPrompted();
        Tenancy::useId($customer->organization_id);
        $this->assertNull(ConversationInsight::find($job->insightId));
        $this->assertSame('Lido.', $customer->latestReadConversationInsight()->first()->content['summary']);
    }

    /** A person's "Reler do zero" is not the rebuild's, and no budget caps it. */
    public function test_reler_do_zero_is_not_capped_by_the_budget(): void
    {
        $customer = $this->readCustomer();
        $this->spend($customer->organization_id, 5_000_000);

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer);

        $this->assertFalse(ConversationInsight::findOrFail(Queue::pushed(AnalyzeConversationHistory::class)->sole()->insightId)->budgeted);
    }

    // ------------------------------------------------- the second roast (Codex)

    /**
     * A person's reset takes over the rebuild's pending row, and the rebuild's
     * older job reaches it first with the ceiling gone. The row is the
     * person's now: it is read, not cancelled.
     */
    public function test_a_persons_reset_survives_the_rebuilds_older_job_past_the_ceiling(): void
    {
        $customer = $this->readCustomer();
        TunedAgent::fake([json_encode(['summary' => 'Relido.', 'topics' => [], 'tone' => 'direto'])]);

        Tenancy::useId($customer->organization_id);
        $this->assertTrue(AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true));
        $automatic = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        $this->assertTrue(AnalyzeConversationHistory::rereadFromScratch($customer));
        $manual = Queue::pushed(AnalyzeConversationHistory::class)->last();
        $this->assertSame($automatic->insightId, $manual->insightId);

        $this->spend($customer->organization_id, 5_000_000);
        $this->execute($automatic);
        $this->execute($manual);

        $row = ConversationInsight::withTrashed()->findOrFail($manual->insightId);
        $this->assertFalse($row->trashed());
        $this->assertSame('done', $row->status);
        $this->assertSame('Relido.', $row->content['summary']);
    }

    /**
     * The race the conditional cancel is for: the rebuild's job has already
     * loaded the row, still budgeted, when the person's reset takes it over.
     * The cancel must match nothing, and the read go ahead for the person.
     */
    public function test_a_reset_landing_after_the_job_loaded_the_row_is_still_read(): void
    {
        $customer = $this->readCustomer();
        TunedAgent::fake([json_encode(['summary' => 'Relido.', 'topics' => [], 'tone' => 'direto'])]);

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true);
        $job = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        $this->spend($customer->organization_id, 5_000_000);

        // The person's takeover, landing the moment the job has read the row.
        $taken = false;
        ConversationInsight::retrieved(function (ConversationInsight $row) use (&$taken, $job) {
            if (! $taken && $row->id === $job->insightId) {
                $taken = true;
                ConversationInsight::whereKey($row->id)->update(['budgeted' => false]);
            }
        });

        $this->execute($job);

        $row = ConversationInsight::withTrashed()->findOrFail($job->insightId);
        $this->assertTrue($taken);
        $this->assertFalse($row->trashed());
        $this->assertSame('done', $row->status);
    }

    // -------------------------------------------------- the third round (Codex)

    /**
     * Two jobs point at one row — the debounce's and a reset's. Only the one
     * that moves it from pending to processing reads it; the other finds
     * nothing to do. Either order.
     */
    #[DataProvider('orders')]
    public function test_two_jobs_on_one_row_read_it_once_in_either_order(string $order): void
    {

        $customer = $this->readCustomer();
        Tenancy::useId($customer->organization_id);
        foreach (range(1, 3) as $ignored) {
            $this->message($customer, daysAgo: 0);
        }
        Queue::fake();
        TunedAgent::fake([json_encode(['summary' => 'Relido.', 'topics' => [], 'tone' => 'direto'])]);

        AnalyzeConversationHistory::queueFor($customer);
        AnalyzeConversationHistory::rereadFromScratch($customer);
        [$old, $reset] = [Queue::pushed(AnalyzeConversationHistory::class)->first(), Queue::pushed(AnalyzeConversationHistory::class)->last()];
        $this->travel(AnalyzeConversationHistory::DEBOUNCE_MINUTES + 1)->minutes();

        foreach ($order === 'reset first' ? [$reset, $old] : [$old, $reset] as $job) {
            $this->execute($job);
        }

        TunedAgent::assertPromptedTimes(1);
        $this->assertSame('done', ConversationInsight::findOrFail($reset->insightId)->status, $order);

    }

    /** @return array<string, array{0: string}> */
    public static function orders(): array
    {
        return ['the reset first' => ['reset first'], 'the old job first' => ['old first']];
    }

    /**
     * Run one after the other, the second job finds the row done; the race is
     * two jobs that both loaded it pending. A worker starts the row the moment
     * this job has read it: this job must not read it a second time.
     */
    public function test_a_job_that_loaded_the_row_pending_does_not_read_it_after_another_started_it(): void
    {
        $customer = $this->readCustomer();
        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer);
        $job = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        TunedAgent::fake([]);

        $started = false;
        ConversationInsight::retrieved(function (ConversationInsight $row) use (&$started, $job) {
            if (! $started && $row->id === $job->insightId) {
                $started = true;
                ConversationInsight::whereKey($row->id)->update(['status' => 'processing']);
            }
        });

        $this->execute($job);

        $this->assertTrue($started);
        TunedAgent::assertNeverPrompted();
    }

    /**
     * The row a reset found pending is started by a worker before the
     * takeover lands: the reset backs off instead of starting a second read
     * beside the one under way.
     */
    public function test_a_reset_backs_off_from_a_row_that_started_meanwhile(): void
    {
        $customer = $this->readCustomer();
        Tenancy::useId($customer->organization_id);
        $pending = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'pending']);

        $started = false;
        ConversationInsight::retrieved(function (ConversationInsight $row) use (&$started, $pending) {
            if (! $started && $row->id === $pending->id) {
                $started = true;
                ConversationInsight::whereKey($row->id)->update(['status' => 'processing']);
            }
        });

        $this->assertFalse(AnalyzeConversationHistory::rereadFromScratch($customer));

        $this->assertTrue($started);
        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->whereIn('status', ['pending', 'processing'])->count());
        Queue::assertNothingPushed();
    }

    /**
     * Selected while the third attempt was 29 minutes stuck, admitted after it
     * crossed 30: the run settles it as the third failure and starts nothing.
     */
    public function test_a_rebuild_that_turns_abandoned_by_admission_is_not_followed_by_a_fourth(): void
    {
        $customer = $this->readCustomer();
        $this->rebuiltAt($customer, daysAgo: 3, status: 'failed');
        $this->rebuiltAt($customer, daysAgo: 2, status: 'failed');

        Tenancy::useId($customer->organization_id);
        $stuck = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing', 'from_scratch' => true]);
        $stuck->forceFill(['updated_at' => now()->subMinutes(AnalyzeConversationHistory::STUCK_AFTER_MINUTES + 1)])->saveQuietly();

        $this->assertFalse(AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true));

        $this->assertSame('failed', $stuck->fresh()->status);
        Queue::assertNothingPushed();
    }

    /**
     * Timestamps keep whole seconds: a message landing in the rebuild's own
     * second is not "before" it, and is handed off when the rebuild is
     * cancelled.
     */
    public function test_a_message_in_the_rebuilds_own_second_is_handed_off(): void
    {
        $this->travelTo(now()->startOfSecond());
        $customer = $this->readCustomer();

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true);
        $job = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        foreach (range(1, 3) as $ignored) {
            $this->message($customer, daysAgo: 0);
        }

        $this->spend($customer->organization_id, 5_000_000);
        TunedAgent::fake([]);
        $this->execute($job);

        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->where('status', 'pending')->count());
        TunedAgent::assertNeverPrompted();
    }

    /**
     * Checked once per job, a job still bought its remaining chunks after the
     * first one used the budget up. A budgeted row reads one chunk per job.
     */
    public function test_a_rebuild_buys_no_chunk_after_the_ceiling(): void
    {
        $customer = $this->readCustomer(messages: 81);
        $calls = 0;
        TunedAgent::fake(function () use (&$calls, $customer) {
            $calls++;
            $this->spend($customer->organization_id, 5_000_000);

            return json_encode(['summary' => 'Lido.', 'topics' => [], 'tone' => 'direto']);
        });

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true);
        $this->execute(Queue::pushed(AnalyzeConversationHistory::class)->sole());
        $this->assertSame(1, $calls);

        $continuation = Queue::pushed(AnalyzeConversationHistory::class)->last();
        $this->assertTrue($continuation->continuing);
        $this->execute($continuation);

        $this->assertSame(1, $calls);
        $this->assertTrue(ConversationInsight::withTrashed()->findOrFail($continuation->insightId)->trashed());
    }

    /**
     * The walk used to yield after its last chunk too, so finishing took a
     * continuation of its own — which the budget then cancelled, throwing
     * away a read paid for in full. Now a walk yields only with work left.
     */
    public function test_a_rebuild_whose_last_chunk_spends_the_budget_still_finishes(): void
    {
        $customer = $this->readCustomer();
        TunedAgent::fake(function () use ($customer) {
            $this->spend($customer->organization_id, 5_000_000);

            return json_encode(['summary' => 'Relido inteiro.', 'topics' => [], 'tone' => 'direto']);
        });

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true);
        $job = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        $this->execute($job);

        $row = ConversationInsight::findOrFail($job->insightId);
        $this->assertSame('done', $row->status);
        $this->assertSame('Relido inteiro.', $row->content['summary']);
        $this->assertArrayNotHasKey('walk', $row->content);
        $this->assertFalse(Queue::pushed(AnalyzeConversationHistory::class)->contains(fn ($queued) => $queued->continuing));
    }

    /**
     * Messages that arrived while the rebuild was in flight could queue
     * nothing. Cancelling for the budget hands them an ordinary read, as a
     * finished read would.
     */
    public function test_a_cancelled_rebuild_hands_what_arrived_meanwhile_to_an_ordinary_read(): void
    {
        $customer = $this->readCustomer(messages: 41);
        TunedAgent::fake(fn () => json_encode(['summary' => 'Leitura parcial.', 'topics' => [], 'tone' => 'direto']));

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true);
        $first = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        $this->execute($first);
        $continuation = Queue::pushed(AnalyzeConversationHistory::class)->last();
        $this->assertTrue($continuation->continuing);

        $this->travel(1)->minutes();
        foreach (range(1, 3) as $ignored) {
            $this->message($customer, daysAgo: 0);
            AnalyzeConversationHistory::queueFor($customer);
        }
        Queue::assertPushed(AnalyzeConversationHistory::class, 2);

        $this->spend($customer->organization_id, 5_000_000);
        $this->execute($continuation);

        Tenancy::useId($customer->organization_id);
        $this->assertTrue(ConversationInsight::withTrashed()->findOrFail($first->insightId)->trashed());
        $handedOff = ConversationInsight::where('customer_id', $customer->id)->where('status', 'pending')->sole();
        $this->assertFalse($handedOff->budgeted);
        $this->assertFalse($handedOff->from_scratch);
        Queue::assertPushed(AnalyzeConversationHistory::class, 3);
    }

    /**
     * …and only what arrived meanwhile: messages already waiting before the
     * rebuild belong to the hourly sweep, under the same ceiling, and handing
     * them off would turn the cancellation into an uncapped read.
     */
    public function test_a_cancelled_rebuild_hands_off_nothing_when_nothing_arrived_meanwhile(): void
    {
        $customer = $this->readCustomer();
        $this->travel(-1)->minutes();
        foreach (range(1, 3) as $ignored) {
            $this->message($customer, daysAgo: 0);
        }
        $this->travel(1)->minutes();

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true);
        $job = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        $this->spend($customer->organization_id, 5_000_000);
        TunedAgent::fake([]);
        $this->execute($job);

        Tenancy::useId($customer->organization_id);
        $this->assertSame(0, ConversationInsight::where('customer_id', $customer->id)->where('status', 'pending')->count());
        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
        TunedAgent::assertNeverPrompted();
    }

    /**
     * Somebody waiting on a read inline (`runNow()`) takes over the rebuild's
     * pending row; no budget may cancel what a person is waiting for.
     */
    public function test_a_read_somebody_waits_on_is_not_cancelled_for_the_budget(): void
    {
        $customer = $this->readCustomer();
        TunedAgent::fake([json_encode(['summary' => 'Relido.', 'topics' => [], 'tone' => 'direto'])]);

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer, budgeted: true);
        $this->spend($customer->organization_id, 5_000_000);
        AnalyzeConversationHistory::runNow($customer);

        $row = ConversationInsight::findOrFail(Queue::pushed(AnalyzeConversationHistory::class)->sole()->insightId);
        $this->assertFalse($row->budgeted);
        $this->assertSame('done', $row->status);
    }

    /**
     * Two failures and an abandoned third: the abandoned one counts as the
     * failure it will become, so neither the run nor the dry run starts a
     * fourth.
     */
    public function test_an_abandoned_third_rebuild_counts_as_the_third_failure(): void
    {
        $customer = $this->readCustomer();
        $this->rebuiltAt($customer, daysAgo: 3, status: 'failed');
        $this->rebuiltAt($customer, daysAgo: 2, status: 'failed');
        $this->rebuiltAt($customer, daysAgo: 1, status: 'processing');

        Tenancy::forget();
        $this->artisan(self::REBUILD, ['--dry-run' => true])->expectsOutputToContain('0 seriam iniciadas')->assertSuccessful();
        $this->rebuild();

        Queue::assertNothingPushed();
    }

    /**
     * The same messages would buy the same summary.
     */
    public function test_a_customer_with_nothing_new_since_the_last_rebuild_is_not_redone(): void
    {
        $customer = $this->readCustomer(messagesDaysAgo: 20);
        $this->rebuiltAt($customer, daysAgo: 10);

        $this->rebuild();

        Queue::assertNothingPushed();
    }

    public function test_an_old_rebuild_with_a_message_since_is_redone(): void
    {
        $customer = $this->readCustomer(messagesDaysAgo: 20);
        $this->rebuiltAt($customer, daysAgo: 10);
        $this->message($customer, daysAgo: 2);

        $this->rebuild();

        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    /**
     * Imported history arrives today dated last year, and is exactly what a
     * rebuild is for. Counted by arrival, as the sweep counts.
     */
    public function test_history_imported_since_the_last_rebuild_counts_by_arrival(): void
    {
        $customer = $this->readCustomer(messagesDaysAgo: 20);
        $this->rebuiltAt($customer, daysAgo: 10);
        $this->message($customer, daysAgo: 300, arrivedDaysAgo: 1);

        $this->rebuild();

        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    public function test_a_message_on_another_sellers_line_is_not_a_reason(): void
    {
        $customer = $this->readCustomer(messagesDaysAgo: 20);
        $this->rebuiltAt($customer, daysAgo: 10);

        Tenancy::useId($customer->organization_id);
        $colleague = User::factory()->create(['organization_id' => $customer->organization_id]);
        $this->message($customer, daysAgo: 1, userId: $colleague->id);

        $this->rebuild();

        Queue::assertNothingPushed();
    }

    /**
     * "Reler do zero" marks its row, so a seller's reset is that week's
     * rebuild and the rebuild does not pay for it twice.
     */
    public function test_reler_do_zero_counts_as_the_weeks_rebuild(): void
    {
        $customer = $this->readCustomer(messagesDaysAgo: 20);

        Tenancy::useId($customer->organization_id);
        AnalyzeConversationHistory::rereadFromScratch($customer);
        $row = $this->rebuiltRow($customer);
        $this->assertTrue($row->from_scratch);
        $row->update(['status' => 'done', 'content' => ['summary' => 'Relido.']]);
        Queue::fake();

        $this->message($customer, daysAgo: 0);
        $this->rebuild();

        Queue::assertNothingPushed();
    }

    public function test_a_read_already_running_is_left_alone(): void
    {
        $customer = $this->readCustomer();

        Tenancy::useId($customer->organization_id);
        $running = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing']);

        $this->rebuild();

        Tenancy::useId($customer->organization_id);
        $this->assertFalse($running->fresh()->from_scratch);
        Queue::assertNothingPushed();
    }

    public function test_a_colleague_thread_is_never_read(): void
    {
        $customer = $this->readCustomer();

        Tenancy::useId($customer->organization_id);
        Customer::whereKey($customer->id)->update(['kind' => CustomerKind::Colleague]);

        $this->rebuild();

        Queue::assertNothingPushed();
    }

    /**
     * One budget for every read nobody's message asked for, per organization.
     */
    public function test_the_sweeps_ceiling_stops_only_the_organization_that_reached_it(): void
    {
        $spent = $this->readCustomer();
        $other = $this->readCustomer();

        $this->spend($spent->organization_id, 5_000_000);

        $this->rebuild();

        $this->assertNull($this->rebuiltRow($spent));
        $this->assertNotNull($this->rebuiltRow($other));
    }

    public function test_a_dry_run_starts_nothing(): void
    {
        $customer = $this->readCustomer();

        Tenancy::forget();
        $this->artisan(self::REBUILD, ['--dry-run' => true])
            ->expectsOutputToContain('1 seriam iniciadas')
            ->assertSuccessful();

        $this->assertNull($this->rebuiltRow($customer));
        Queue::assertNothingPushed();
    }

    public function test_it_leaves_no_tenant_behind(): void
    {
        $this->readCustomer();

        $this->rebuild();

        $this->assertNull(Tenancy::current());
    }

    // ---------------------------------------------------------------- helpers

    private function rebuild(): void
    {
        Tenancy::forget();

        $this->artisan(self::REBUILD)->assertSuccessful();
    }

    private function customer(): Customer
    {
        $organizationId = Organization::factory()->create()->id;
        $owner = User::factory()->create(['organization_id' => $organizationId]);

        Tenancy::useId($organizationId);

        return Customer::create(['name' => 'Fulano', 'assigned_to' => $owner->id, 'created_by' => $owner->id]);
    }

    /** As a worker runs it: no tenant going in, the job's own coming out for the assertions. */
    private function execute(AnalyzeConversationHistory $job): void
    {
        Tenancy::forget();
        $job->handle(app(ConversationInsightService::class));
        Tenancy::useId($job->organizationId);
    }

    /** A customer with a finished, incremental read covering its messages. */
    private function readCustomer(int $messagesDaysAgo = 3, int $messages = 3): Customer
    {
        $customer = $this->customer();

        foreach (range(1, $messages) as $ignored) {
            $this->message($customer, daysAgo: $messagesDaysAgo);
        }

        Tenancy::useId($customer->organization_id);
        $read = ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Lido.', 'covered_through_id' => Interaction::where('customer_id', $customer->id)->max('id')],
        ]);
        $read->forceFill(['created_at' => now()->subDays($messagesDaysAgo)])->saveQuietly();

        return $customer;
    }

    private function rebuiltAt(Customer $customer, int $daysAgo, string $status = 'done'): void
    {
        Tenancy::useId($customer->organization_id);

        $row = ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => $status,
            'from_scratch' => true,
            'content' => $status === 'done' ? ['summary' => 'Relido do zero.'] : null,
        ]);
        $row->forceFill(['created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)])->saveQuietly();
    }

    private function spend(int $organizationId, int $micros): void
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
        ]);
    }

    private function message(Customer $customer, int $daysAgo, ?int $arrivedDaysAgo = null, ?int $userId = null): void
    {
        Tenancy::useId($customer->organization_id);

        Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $userId ?? $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Mensagem '.uniqid(),
            'occurred_at' => now()->subDays($daysAgo),
            'metadata' => ['direction' => 'in'],
        ])->forceFill(['created_at' => now()->subDays($arrivedDaysAgo ?? $daysAgo)])->saveQuietly();
    }

    private function rebuiltRow(Customer $customer): ?ConversationInsight
    {
        Tenancy::useId($customer->organization_id);

        return ConversationInsight::where('customer_id', $customer->id)->where('from_scratch', true)->latest('id')->first();
    }
}
