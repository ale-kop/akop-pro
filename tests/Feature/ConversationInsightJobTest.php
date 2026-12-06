<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Jobs\DeliverNextStep;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\ConversationInsightService;
use App\Support\Tenancy;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * AnalyzeConversationHistory::queueFor() is what replaced the panel's manual
 * "Analisar histórico" button — RecordWhatsAppEvent calls it after every new
 * interaction, so this covers the trigger's own dedup logic, never covered by
 * the old button-click test.
 */
class ConversationInsightJobTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * The deferral must not be handed to a queue that cannot defer.
     *
     * This is the only test in the file that does **not** call `Queue::fake()`,
     * and that is the whole point: under `sync` — which is what the suite runs
     * on — a dispatch with `->delay()` executes immediately, inside the
     * dispatch. `maybeRun()` then finds the same unexpired quiet window and
     * defers again, and again, until the process dies a quarter of a million
     * frames deep with `Premature end of PHP process` and nothing in the
     * message naming the method responsible.
     *
     * Nothing in the application reaches it today — production is `redis`, and
     * every other caller here fakes the queue — which is precisely why it needs
     * a test rather than a comment. It is armed for whoever writes the next one
     * without the fake.
     *
     * Without the guard this does not fail — it takes the whole run with it,
     * as a stack overflow or as a pass that simply never returns, depending on
     * which limit the machine hits first. Verified by removing the guard: the
     * single-test run was still going at two minutes.
     */
    public function test_a_queue_that_cannot_defer_is_not_asked_to(): void
    {
        TunedAgent::fake([]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->conversation($customer);

        $this->assertInstanceOf(
            SyncQueue::class,
            Queue::connection(),
            'This test is only meaningful on a connection that runs delayed jobs immediately.',
        );

        AnalyzeConversationHistory::queueFor($customer);

        // Still pending, which is what the deferral was going to leave behind
        // anyway: the next message touches it forward and the read happens once
        // the conversation actually settles.
        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);

        $this->assertNotNull($insight);
        $this->assertSame('pending', $insight->status);

        // And nothing was read, because the window has not passed.
        TunedAgent::assertNeverPrompted();
    }

    /**
     * The same loop under a partial fake, which records only the jobs it names
     * and runs the rest on the real connection. `Queue::connection()` answers
     * with the fake there, so a guard reading only that let this job through
     * to `sync`; `AssistantCommandTest` faking only `DeliverNextStep` hit it
     * whenever a read ended with the customer worth reading again.
     */
    public function test_a_partial_fake_that_runs_this_job_is_not_asked_to_defer_it(): void
    {
        TunedAgent::fake([]);
        Queue::fake([DeliverNextStep::class]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->conversation($customer);

        $this->assertSame('sync', config('queue.connections.'.config('queue.default').'.driver'));

        AnalyzeConversationHistory::queueFor($customer);

        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);

        $this->assertNotNull($insight);
        $this->assertSame('pending', $insight->status);
        TunedAgent::assertNeverPrompted();
    }

    public function test_queue_for_creates_a_pending_insight_and_dispatches(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $this->conversation($customer);

        AnalyzeConversationHistory::queueFor($customer);

        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);

        $this->assertNotNull($insight);
        $this->assertSame('pending', $insight->status);

        Queue::assertPushed(
            AnalyzeConversationHistory::class,
            fn ($job) => $job->organizationId === $user->organization_id && $job->insightId === $insight->id,
        );
    }

    /**
     * WhatsApp delivers one webhook per message, close to real time — with no
     * debounce, a customer trading 100 messages in a day would mean close to
     * 100 AI calls. The delay is what turns every message arriving inside
     * the window into a no-op via the pending-row guard, instead of a
     * separate queued job each.
     */
    public function test_queue_for_delays_the_dispatch_to_debounce_a_chatty_conversation(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $this->conversation($customer);

        AnalyzeConversationHistory::queueFor($customer);

        Queue::assertPushed(AnalyzeConversationHistory::class, function ($job) {
            return $job->delay !== null
                && $job->delay->greaterThan(now()->addMinutes(AnalyzeConversationHistory::DEBOUNCE_MINUTES)->subSecond())
                && $job->delay->lessThanOrEqualTo(now()->addMinutes(AnalyzeConversationHistory::DEBOUNCE_MINUTES)->addSecond());
        });
    }

    /**
     * A burst of webhook deliveries for the same customer (or several
     * messages in one payload) must not pile up duplicate jobs — and the
     * second call has to bump updated_at, which is what pushes the quiet
     * window forward (see the reschedule test below).
     */
    public function test_queue_for_touches_a_pending_insight_instead_of_creating_a_second_one(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $this->conversation($customer);

        AnalyzeConversationHistory::queueFor($customer);
        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);

        // Backdated on purpose, so the touch below is verifiably later —
        // real timestamps in a fast test run can otherwise land in the same
        // second.
        $insight->updated_at = now()->subMinutes(1);
        $insight->save();
        $backdated = $insight->updated_at;

        AnalyzeConversationHistory::queueFor($customer);

        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->count());
        $this->assertTrue($insight->fresh()->updated_at->greaterThan($backdated));
        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    /**
     * A message that lands after the run was scheduled must not let it fire
     * on the old, now-stale window — it reschedules itself against the new
     * one instead. Self-rescheduling, not running: the row stays 'pending'
     * and no AI call happens yet.
     */
    public function test_the_job_reschedules_itself_when_the_conversation_is_still_active(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $insight = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'pending']);

        // Simulate queueFor()'s touch() from a message that arrived after
        // this job was originally scheduled.
        $insight->updated_at = now();
        $insight->save();

        Tenancy::forget();

        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->handle(app(ConversationInsightService::class));

        Tenancy::useId($user->organization_id);

        $this->assertSame('pending', ConversationInsight::find($insight->id)->status);

        Queue::assertPushed(AnalyzeConversationHistory::class, fn ($job) => $job->insightId === $insight->id);
        TunedAgent::assertNeverPrompted();
    }

    /**
     * The saving, stated as the behaviour that produces it.
     *
     * The debounce collapses a burst and only a burst, so two messages half an
     * hour apart used to be two quiet windows and two model calls — and that is
     * the ordinary rhythm of selling over WhatsApp, not an edge case. It made
     * this the largest line in the meter: 35% of every AI call the product
     * made, on a read nobody asked for, following the customer's chattiness
     * rather than the organization's use of the product.
     *
     * Nothing is created here, which is the half worth asserting separately:
     * the panel polls a row, so declining after one existed would trade a model
     * call for a permanent spinner.
     */
    public function test_a_single_new_message_is_not_worth_a_model_call(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'ok', $this->minutesAgo(5));

        AnalyzeConversationHistory::queueFor($customer);

        $this->assertSame(0, ConversationInsight::where('customer_id', $customer->id)->count());
        Queue::assertNothingPushed();
    }

    /**
     * And the line it is drawn at, from the other side — a test that only
     * proved the refusal would pass against a trigger that had stopped working
     * altogether.
     */
    public function test_the_third_message_is_worth_one(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);

        $this->interaction($customer, 'Oi', $this->minutesAgo(10));
        $this->interaction($customer, 'Tudo bem?', $this->minutesAgo(5));
        AnalyzeConversationHistory::queueFor($customer);
        Queue::assertNothingPushed();

        $this->interaction($customer, 'Queria falar sobre a proposta', $this->minutesAgo(1));
        AnalyzeConversationHistory::queueFor($customer);

        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    /**
     * What is counted is what the *summary* has not covered, not what the
     * customer has ever sent.
     *
     * Read from the latest summary's `covered_until` — the same watermark the
     * next prompt would be built around — so a customer with a long history
     * already read is back to needing three new ones, rather than being
     * permanently over the threshold on the strength of a conversation that
     * was summarised months ago.
     */
    public function test_the_count_starts_at_the_last_summary_not_at_the_first_message(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);

        foreach (range(1, 9) as $i) {
            $this->interaction($customer, "Mensagem antiga {$i}", $this->minutesAgo(120 - $i));
        }

        $covered = $this->minutesAgo(111);

        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Já lido', 'covered_until' => $covered],
        ]);

        $this->interaction($customer, 'Uma nova só', $this->minutesAgo(5));

        AnalyzeConversationHistory::queueFor($customer);

        Queue::assertNothingPushed();
    }

    /**
     * Late history is counted where it arrived, not where it is dated: three
     * old messages written after the read are worth one, though every one of
     * them is older than what the read covered.
     */
    public function test_history_that_arrives_after_a_read_is_counted_for_the_next(): void
    {
        Queue::fake();

        $customer = $this->customer($this->user());
        $read = $this->interaction($customer, 'Já lido', $this->minutesAgo(30));

        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Já lido', 'covered_until' => $this->minutesAgo(30), 'covered_through_id' => $read->id],
        ]);

        foreach (range(1, AnalyzeConversationHistory::MIN_NEW_INTERACTIONS) as $i) {
            $this->interaction($customer, "Histórico antigo {$i}", now()->subMonths(3)->addMinutes($i)->format('Y-m-d H:i:s'));
        }

        AnalyzeConversationHistory::queueFor($customer);

        Queue::assertPushed(AnalyzeConversationHistory::class);
    }

    /**
     * The migration that gave every read its arrival mark: the mark is what
     * the read could have seen, and a customer with messages written after it
     * but dated before it is queued for a read.
     */
    public function test_the_migration_marks_each_read_by_arrival_and_queues_the_late_ones(): void
    {
        Queue::fake();

        $late = $this->customer($this->user());
        $seen = $this->interaction($late, 'Lido', '2026-08-02 09:00:00');
        $seen->forceFill(['created_at' => now()->subHours(2)])->saveQuietly();
        $insight = ConversationInsight::create([
            'customer_id' => $late->id,
            'status' => 'done',
            'content' => ['summary' => 'Já lido', 'covered_until' => '2026-08-02 09:00:00'],
        ]);
        $insight->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
        foreach (range(1, AnalyzeConversationHistory::MIN_NEW_INTERACTIONS) as $i) {
            $this->interaction($late, "Histórico {$i}", "2026-07-1{$i} 10:00:00");
        }

        $current = Customer::create(['name' => 'Em Dia', 'assigned_to' => $late->assigned_to, 'created_by' => $late->assigned_to]);
        $this->interaction($current, 'Lido também', '2026-08-03 09:00:00')->forceFill(['created_at' => now()->subHours(2)])->saveQuietly();
        $other = ConversationInsight::create([
            'customer_id' => $current->id,
            'status' => 'done',
            'content' => ['summary' => 'Já lido', 'covered_until' => '2026-08-03 09:00:00'],
        ]);

        // Inside the tenant: deployed, it runs on the owner connection; here the
        // rows live in this test's transaction on the application connection.
        (require database_path('migrations/2026_11_07_214010_mark_conversation_reads_by_arrival.php'))->up();

        $this->assertSame($seen->id, $insight->fresh()->content['covered_through_id']);
        $this->assertNotNull($other->fresh()->content['covered_through_id']);
        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
        $this->assertSame(1, ConversationInsight::where('customer_id', $late->id)->where('status', 'pending')->count());
        $this->assertSame(0, ConversationInsight::where('customer_id', $current->id)->where('status', 'pending')->count());
    }

    /**
     * The escape hatch: the threshold delays a small batch, it never strands
     * one.
     *
     * A conversation that stops one message short would otherwise keep it out
     * of the summary for as long as it stayed quiet. There is no sweep behind
     * this and deliberately so — the condition is evaluated when the *next*
     * message arrives, whenever that is, and `runNow()` ignores all of it for
     * somebody about to act on the dossier.
     */
    public function test_a_message_left_waiting_a_day_is_read_on_its_own(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);

        $this->interaction(
            $customer,
            'Ficou de me mandar o contrato',
            now()->subHours(AnalyzeConversationHistory::STALE_AFTER_HOURS + 1)->format('Y-m-d H:i:s'),
        );

        AnalyzeConversationHistory::queueFor($customer);

        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    /**
     * `runNow()` is the freshness backstop and answers to none of this.
     *
     * It exists for the one moment staleness actually costs something —
     * somebody about to act on the dossier — and the threshold is a statement
     * about what is worth paying for *unprompted*. A read somebody is waiting
     * on is prompted by definition.
     */
    public function test_run_now_reads_a_single_new_message_the_threshold_declined(): void
    {
        TunedAgent::fake([json_encode([
            'summary' => 'Cliente confirmou o horário.',
            'topics' => ['Agendamento'],
            'tone' => 'curto e direto',
        ])]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'confirmado', now()->format('Y-m-d H:i:s'));

        AnalyzeConversationHistory::queueFor($customer);
        $this->assertSame(0, ConversationInsight::where('customer_id', $customer->id)->count());

        AnalyzeConversationHistory::runNow($customer);

        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);
        $this->assertNotNull($insight);
        $this->assertSame('done', $insight->status);
        $this->assertSame('Cliente confirmou o horário.', $insight->content['summary']);
    }

    public function test_queue_for_does_nothing_while_one_is_processing(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing']);

        AnalyzeConversationHistory::queueFor($customer);

        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->count());
        Queue::assertNothingPushed();
    }

    /**
     * Finishing a rolling read queues nothing behind it.
     *
     * A second model call chained onto this one — reading the summary just
     * written, to derive something from it — would be an inference on top of
     * an inference, feeding prompts that already carry the raw messages
     * verbatim, and queued by the webhook rather than by anybody asking.
     *
     * Asserted rather than left to the absence of code: this runs from the
     * webhook, so such a chain would cost money on every chatty customer
     * before anyone saw a screen.
     */
    public function test_finishing_a_read_queues_no_further_analysis(): void
    {
        Queue::fake();

        TunedAgent::fake([json_encode([
            'summary' => 'Cliente perguntando sobre prazos.',
            'topics' => ['Prazo'],
            'tone' => 'direto',
        ])]);

        $user = $this->user();
        $customer = $this->customer($user);

        for ($i = 0; $i < 6; $i++) {
            $this->interaction($customer, "Mensagem {$i}", "2026-08-0{$this->day($i)} 10:00:00");
        }

        $insight = $this->quietPendingInsight($customer);

        Tenancy::forget();

        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->handle(app(ConversationInsightService::class));

        Tenancy::useId($user->organization_id);

        $this->assertSame('done', $insight->fresh()->status);

        Queue::assertNothingPushed();
    }

    /**
     * The one moment freshness actually matters — somebody about to act on
     * the dossier (see Dossier::for()) — bypasses the
     * debounce window entirely instead of waiting out DEBOUNCE_MINUTES.
     */
    public function test_run_now_bypasses_the_debounce_window(): void
    {
        TunedAgent::fake([json_encode([
            'summary' => 'Resumo imediato.',
            'topics' => ['Prazo'],
            'tone' => 'direto',
        ])]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Mensagem recém-chegada', now()->format('Y-m-d H:i:s'));

        AnalyzeConversationHistory::runNow($customer);

        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);

        $this->assertSame('done', $insight->status);
        $this->assertSame('Resumo imediato.', $insight->content['summary']);
    }

    /**
     * A run already in flight right now must not be read twice — whatever
     * it finds when it queries is already as fresh as this call could make
     * it.
     */
    /**
     * "Reler do zero" inherits nothing: the rolling read treats the summary on
     * record as ground truth and never contradicts it, so this is the one way
     * a wrong sentence leaves. The whole history goes back to the model, with
     * no "Resumo anterior" in the prompt.
     */
    public function test_a_reread_from_scratch_walks_the_whole_history_without_the_previous_summary(): void
    {
        TunedAgent::fake([json_encode(['summary' => 'Relido.', 'topics' => [], 'tone' => 'direto'])]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->conversation($customer);

        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Frase errada herdada.', 'topics' => [], 'tone' => 'x', 'covered_through_id' => PHP_INT_MAX],
        ]);

        AnalyzeConversationHistory::rereadFromScratch($customer);

        $fresh = ConversationInsight::where('customer_id', $customer->id)->latest('id')->first();

        $this->assertSame('done', $fresh->status);
        $this->assertSame('Relido.', $fresh->content['summary']);
        TunedAgent::assertPrompted(fn ($prompt) => ! str_contains($prompt->prompt, 'Frase errada herdada')
            && ! str_contains($prompt->prompt, 'Resumo anterior')
            && str_contains($prompt->prompt, 'Mensagem 0')
            && str_contains($prompt->prompt, 'Mensagem 2'));
        // And the next rolling read resumes from the fresh row.
        $this->assertSame('Relido.', $customer->fresh()->latestReadConversationInsight->content['summary']);
    }

    /** A person asked for it, so it is not debounced like a message is. */
    public function test_a_reread_from_scratch_is_queued_now_not_after_the_quiet_window(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);

        AnalyzeConversationHistory::rereadFromScratch($customer);

        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);

        $this->assertSame('pending', $insight->status);
        Queue::assertPushed(AnalyzeConversationHistory::class, fn ($job) => $job->fresh && $job->delay === null);
    }

    /**
     * The roast's repro (2026-11-12): a reset takes over a debounced pending
     * row whose own delayed job is still queued. Whichever job reaches the row
     * first reads it, and it has to read it from scratch — the row says so,
     * whatever the job was queued as.
     */
    public function test_the_old_delayed_job_reads_a_reset_row_from_scratch_too(): void
    {
        Queue::fake();
        TunedAgent::fake([json_encode(['summary' => 'Relido.', 'topics' => [], 'tone' => 'direto'])]);

        $customer = $this->customer($this->user());
        $this->conversation($customer);
        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Frase errada herdada.', 'covered_through_id' => 0],
        ]);

        AnalyzeConversationHistory::queueFor($customer);
        $oldJob = Queue::pushed(AnalyzeConversationHistory::class)->sole();
        AnalyzeConversationHistory::rereadFromScratch($customer);
        $resetJob = Queue::pushed(AnalyzeConversationHistory::class)->last();
        $this->assertFalse($oldJob->fresh);

        $this->travel(AnalyzeConversationHistory::DEBOUNCE_MINUTES + 1)->minutes();
        Tenancy::forget();
        $oldJob->handle(app(ConversationInsightService::class));
        $resetJob->handle(app(ConversationInsightService::class));

        Tenancy::useId($customer->organization_id);
        $row = ConversationInsight::findOrFail($oldJob->insightId);
        $this->assertSame('done', $row->status);
        $this->assertSame('Relido.', $row->content['summary']);
        TunedAgent::assertNotPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Frase errada herdada'));
    }

    /** A read already reading would be raced on the same rows. */
    public function test_a_reread_from_scratch_leaves_a_processing_run_alone(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing']);

        AnalyzeConversationHistory::rereadFromScratch($customer);

        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->count());
        Queue::assertNothingPushed();
    }

    public function test_run_now_does_nothing_while_a_run_is_already_processing(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing']);

        AnalyzeConversationHistory::runNow($customer);

        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->count());
        TunedAgent::assertNeverPrompted();
    }

    /**
     * Once run_now() has already handled a row, the delayed job originally
     * scheduled for it must find nothing left to do — otherwise a rep
     * asking for a recommendation mid-window would pay for the same read twice:
     * once immediately, once again when the original delay elapses.
     */
    public function test_the_delayed_job_is_a_no_op_once_run_now_already_handled_it(): void
    {
        TunedAgent::fake([json_encode([
            'summary' => 'Resumo único.',
            'topics' => [],
            'tone' => 'direto',
        ])]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Mensagem', now()->format('Y-m-d H:i:s'));

        AnalyzeConversationHistory::runNow($customer);
        $insight = ConversationInsight::firstWhere('customer_id', $customer->id);
        $this->assertSame('done', $insight->status);

        Tenancy::forget();

        // Simulates the originally-scheduled delayed job waking up later —
        // only one fake response was provided, so a second AI call here
        // would fail the test outright.
        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->handle(app(ConversationInsightService::class));

        Tenancy::useId($user->organization_id);

        $this->assertSame('Resumo único.', ConversationInsight::find($insight->id)->content['summary']);
    }

    /**
     * A pending row whose debounce window has already elapsed — the
     * direct-handle() tests below invoke the job without going through the
     * real delay, so a freshly created row (updated_at == now) would always
     * read as "still active" and just reschedule itself. Backdating
     * updated_at is what simulates the delay having actually passed.
     */
    private function quietPendingInsight(Customer $customer): ConversationInsight
    {
        $insight = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'pending']);

        $insight->updated_at = now()->subMinutes(AnalyzeConversationHistory::DEBOUNCE_MINUTES + 1);
        $insight->save();

        return $insight;
    }

    private function day(int $i): int
    {
        return $i + 1;
    }

    /**
     * A naive "Y-m-d H:i:s" the recent past, which is what `occurred_at` holds
     * and what `covered_until` is compared against.
     *
     * Relative rather than a literal date, because `STALE_AFTER_HOURS` makes
     * the *age* of a message load-bearing: a fixture written as a fixed date
     * silently ages past the escape hatch, and a test asserting that nothing
     * was queued then passes for a while and starts failing on a calendar
     * nobody is watching. Two of these were written that way first and failed
     * the day after.
     */
    private function minutesAgo(int $minutes): string
    {
        return now()->subMinutes($minutes)->format('Y-m-d H:i:s');
    }

    /**
     * A conversation with enough in it to be worth reading.
     *
     * Every `queueFor()` test needs this now: the trigger declines a customer
     * with less than `MIN_NEW_INTERACTIONS` uncovered messages, so a customer
     * created bare — which is what these tests used to use — never reaches the
     * dispatch mechanics they are actually about.
     */
    private function conversation(Customer $customer): void
    {
        for ($i = 0; $i < AnalyzeConversationHistory::MIN_NEW_INTERACTIONS; $i++) {
            $this->interaction($customer, "Mensagem {$i}", "2026-08-0{$this->day($i)} 10:00:00");
        }
    }

    private function interaction(Customer $customer, string $content, string $occurredAt): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $occurredAt,
        ]);
    }

    private function customer(User $owner): Customer
    {
        Tenancy::useId($owner->organization_id);

        return Customer::create([
            'name' => 'Fulano de Tal',
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }

    private function user(): User
    {
        return User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);
    }
}
