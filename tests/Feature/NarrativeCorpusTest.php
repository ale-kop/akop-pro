<?php

namespace Tests\Feature;

use App\Enums\DealStatus;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\User;
use App\Support\Experiments\NarrativeGateCorpus;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Gate B of docs-and-specs/customer-ficha-phase-2.md, step 2. The corpus is a
 * measurement fixture, so what is tested is that it measures what it says:
 * every fact sits outside the window, the narrative stops where `before`
 * stops, and the live changes land on the record and not in the read.
 */
class NarrativeCorpusTest extends TestCase
{
    use RefreshesTenantDatabase;

    private NarrativeGateCorpus $corpus;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corpus = app(NarrativeGateCorpus::class);
    }

    /**
     * The design in one assertion per customer: the decisive fact is older
     * than anything the prompt shows, even before the recent messages land —
     * so when the "with" output uses it, it came through the narrative.
     */
    public function test_every_customers_fact_is_older_than_the_window(): void
    {
        $definitions = $this->corpus->definitions();

        $this->assertCount(15, $definitions);

        foreach ($definitions as $definition) {
            $before = count($definition['before']);
            $after = count($definition['after']);

            $this->assertGreaterThan(
                NarrativeGateCorpus::window(),
                $before - $definition['fact_at'],
                "{$definition['name']}: the fact is inside the window at the end of the before phase.",
            );
            $this->assertGreaterThanOrEqual(25, $before + $after, "{$definition['name']}: too short for --min-messages=25.");
            $this->assertNotEmpty($definition['after'], "{$definition['name']}: nothing happens after the read.");
            $this->assertContains($definition['truth']['verdict'], ['act', 'wait', 'their_move', 'not_enough']);
            $this->assertNotEmpty($definition['truth']['carry']);
            $this->assertNotEmpty($definition['truth']['stale']);
        }

        $this->assertSame(15, count(array_unique(array_column($definitions, 'number'))));
    }

    public function test_before_writes_the_history_and_queues_one_fresh_read_per_customer(): void
    {
        Queue::fake();

        $this->artisan('akop:narrative-corpus', ['phase' => 'before', '--force' => true])->assertSuccessful();

        $seller = User::where('email', NarrativeGateCorpus::SELLER_EMAIL)->firstOrFail();
        $expected = array_sum(array_map(fn ($d) => count($d['before']), $this->corpus->definitions()));

        $this->assertSame(15, Customer::where('assigned_to', $seller->id)->count());
        $this->assertSame($expected, Interaction::count());
        $this->assertSame(15, ConversationInsight::where('status', 'pending')->count());
        Queue::assertPushed(AnalyzeConversationHistory::class, 15);

        // Idempotent: a second run adds nothing.
        $this->artisan('akop:narrative-corpus', ['phase' => 'before', '--force' => true])->assertSuccessful();

        $this->assertSame(15, Customer::count());
        $this->assertSame($expected, Interaction::count());
    }

    /**
     * The point of the two phases is a narrative that stops where `before`
     * stopped. `after` with a read still pending would let the read swallow
     * the recent messages and the trap with them.
     */
    public function test_after_waits_for_every_read_and_then_writes_the_recent_messages_and_the_outcomes(): void
    {
        Queue::fake();

        $this->artisan('akop:narrative-corpus', ['phase' => 'before', '--force' => true])->assertSuccessful();
        $before = Interaction::count();

        $this->artisan('akop:narrative-corpus', ['phase' => 'after'])->assertFailed();
        $this->assertSame($before, Interaction::count());

        ConversationInsight::query()->update(['status' => 'done', 'content' => ['summary' => 'Lido.', 'topics' => [], 'tone' => 'direto']]);

        $this->artisan('akop:narrative-corpus', ['phase' => 'after'])
            ->expectsOutputToContain('akop:compare-narrative')
            ->assertSuccessful();

        $expected = array_sum(array_map(fn ($d) => count($d['before']) + count($d['after']), $this->corpus->definitions()));
        $this->assertSame($expected, Interaction::count());

        $lost = Customer::where('whatsapp_number', '5520980010010')->firstOrFail();
        $won = Customer::where('whatsapp_number', '5520980010011')->firstOrFail();
        $this->assertSame(DealStatus::Lost, Deal::where('customer_id', $lost->id)->firstOrFail()->status);
        $this->assertSame(DealStatus::Won, Deal::where('customer_id', $won->id)->firstOrFail()->status);
        $this->assertSame(13, Deal::where('status', DealStatus::Open)->count());

        // No reread: the narrative stays the before phase's.
        Queue::assertPushed(AnalyzeConversationHistory::class, 15);
        $this->assertSame(15, ConversationInsight::where('status', 'done')->count());
    }

    public function test_the_corpus_never_runs_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        Queue::fake();

        $this->artisan('akop:narrative-corpus', ['phase' => 'before', '--force' => true])->assertFailed();

        $this->assertNull(User::where('email', NarrativeGateCorpus::SELLER_EMAIL)->first());
        Queue::assertNothingPushed();
    }
}
