<?php

namespace Tests\Feature;

use App\Actions\Agenda\RecordPendingRequests;
use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Services\ConversationInsightService;
use App\Services\Customers\Dossier;
use App\Services\Customers\RecommendationService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * One number is one customer, and it can write to two sellers' lines. What is
 * derived about the customer reads only its own seller's line; what the
 * timeline lists is only what the viewer may read (owner's decision,
 * 2026-11-10; `Interaction::scopeOnTheSellersLine()`).
 *
 * The bug it pins: a customer with messages on its seller's line and a few on
 * another seller's, whose summary, tasks and events were read from both.
 */
class SellersLineTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const OURS = 'Mensagem-da-linha-da-Ana';

    private const THEIRS = 'Mensagem-da-linha-do-Bruno';

    private User $ana;

    private User $bruno;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->ana = User::factory()->create();
        $this->bruno = User::factory()->create(['organization_id' => $this->ana->organization_id]);
        Tenancy::useId($this->ana->organization_id);

        $this->customer = Customer::create([
            'name' => 'Roberto Lima', 'assigned_to' => $this->ana->id, 'created_by' => $this->ana->id,
        ]);
    }

    public function test_the_dossier_reads_only_the_sellers_line(): void
    {
        $this->message($this->ana, self::OURS);
        $this->message($this->bruno, self::THEIRS);

        $dossier = app(Dossier::class)->for($this->customer, refresh: false);

        $this->assertStringContainsString(self::OURS, $dossier);
        $this->assertStringNotContainsString(self::THEIRS, $dossier);
    }

    /** A record somebody logged is the team's, whoever logged it. */
    public function test_a_record_logged_by_another_seller_is_still_read(): void
    {
        $this->message($this->bruno, 'Ligação registrada pelo Bruno', type: InteractionType::Call);

        $this->assertStringContainsString('Ligação registrada pelo Bruno', app(Dossier::class)->for($this->customer, refresh: false));
    }

    public function test_the_scan_reads_only_the_sellers_line(): void
    {
        $this->message($this->ana, self::OURS, at: now()->subHour());
        $this->message($this->bruno, self::THEIRS, at: now()->subMinutes(50));
        TunedAgent::fake([json_encode(['pending' => [], 'promises' => []])]);

        app(RecordPendingRequests::class)->handle($this->customer->refresh());

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, self::OURS)
            && ! str_contains($prompt->prompt, self::THEIRS));
    }

    /**
     * A message on another seller's line neither makes the customer worth a
     * scan nor holds back one that is.
     */
    public function test_another_sellers_line_neither_starts_nor_holds_back_the_scan(): void
    {
        $this->message($this->bruno, self::THEIRS, at: now()->subHour());

        $this->assertFalse(RecordPendingRequests::candidates()->whereKey($this->customer->id)->exists());

        $this->message($this->ana, self::OURS, at: now()->subHour());
        $this->message($this->bruno, 'ainda falando com o Bruno', at: now()->subMinute());

        $this->assertTrue(RecordPendingRequests::candidates()->whereKey($this->customer->id)->exists());
    }

    public function test_the_conversation_summary_reads_only_the_sellers_line(): void
    {
        $this->message($this->ana, self::OURS);
        $this->message($this->bruno, self::THEIRS);
        TunedAgent::fake([json_encode(['summary' => 'Resumo.', 'topics' => [], 'tone' => 'direto'])]);

        app(ConversationInsightService::class)->generate($this->customer);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, self::OURS)
            && ! str_contains($prompt->prompt, self::THEIRS));
    }

    /** Three messages on another seller's line are not three new messages to summarize. */
    public function test_another_sellers_line_does_not_queue_a_summary(): void
    {
        foreach (range(1, AnalyzeConversationHistory::MIN_NEW_INTERACTIONS) as $n) {
            $this->message($this->bruno, self::THEIRS." {$n}");
        }

        AnalyzeConversationHistory::queueFor($this->customer);

        $this->assertSame(0, $this->customer->conversationInsights()->count());
        $this->travel(AnalyzeConversationHistory::STALE_AFTER_HOURS + 1)->hours();
        $this->assertFalse(AnalyzeConversationHistory::sweepCandidates()->whereKey($this->customer->id)->exists());
    }

    /** The recommendation's cache is keyed on what it read; another seller's message is not that. */
    public function test_another_sellers_message_keeps_the_recommendation_cached(): void
    {
        $this->message($this->ana, self::OURS);
        TunedAgent::fake([json_encode([
            'verdict' => 'act', 'because' => 'Pediu e ninguém respondeu.', 'message' => 1, 'channel' => 'whatsapp',
            'opening' => 'Oi, Roberto.', 'offer' => null, 'avoid' => null, 'until' => null,
        ])]);
        $service = app(RecommendationService::class);
        $service->for($this->customer, refresh: false);

        $this->message($this->bruno, self::THEIRS);
        $this->assertNotNull($service->cached($this->customer->refresh()));

        $this->message($this->ana, 'Outra da Ana');
        $this->assertNull($service->cached($this->customer->refresh()));
    }

    public function test_the_timeline_lists_only_what_the_viewer_may_read(): void
    {
        $ours = $this->message($this->ana, self::OURS);
        $theirs = $this->message($this->bruno, self::THEIRS);

        $this->actingAs($this->ana)->get(route('customers.show', $this->customer))->customerPanel()
            ->assertOk()
            ->assertSee('id="interaction-'.$ours->id.'"', false)
            ->assertDontSee('id="interaction-'.$theirs->id.'"', false);

        $this->actingAs($this->bruno)->get(route('customers.show', $this->customer))->customerPanel()
            ->assertOk()
            ->assertSee('id="interaction-'.$theirs->id.'"', false)
            ->assertDontSee('id="interaction-'.$ours->id.'"', false);
    }

    /** "Ver no histórico" cannot be pointed at a row the viewer may not see. */
    public function test_the_window_cannot_be_opened_on_another_sellers_message(): void
    {
        foreach (range(1, 40) as $n) {
            $this->message($this->ana, "Ana {$n} ", at: now()->subMinutes(100 - $n));
        }
        $theirs = $this->message($this->bruno, self::THEIRS, at: now()->subMinutes(80));

        $this->actingAs($this->ana)
            ->get(route('customers.show', [$this->customer, 'filter' => ['around' => $theirs->id]]))->customerPanel()
            ->assertOk()
            ->assertDontSee('Mostrando a conversa em torno de')
            ->assertDontSee('id="interaction-'.$theirs->id.'"', false);
    }

    // ------------------------------------------- "when did we last talk"

    /**
     * Every last-contact signal reads this relation: the list's "Aguardando
     * você", "Para decidir hoje", the stale strip, the assistant's last
     * contact. Eager and lazy must agree.
     */
    public function test_the_last_contact_is_on_the_sellers_line(): void
    {
        $ours = $this->message($this->ana, self::OURS, at: now()->subDays(3));
        $this->message($this->bruno, self::THEIRS, at: now()->subHour());

        $this->assertSame($ours->id, $this->customer->refresh()->latestInteraction->id);
        $this->assertSame($ours->id, Customer::with('latestInteraction')->find($this->customer->id)->latestInteraction->id);
    }

    public function test_a_record_by_anybody_still_counts_as_contact(): void
    {
        $this->message($this->ana, self::OURS, at: now()->subDays(3));
        $call = $this->message($this->bruno, 'Ligação', at: now()->subHour(), type: InteractionType::Call);

        $this->assertSame($call->id, Customer::with('latestInteraction')->find($this->customer->id)->latestInteraction->id);
    }

    /** Another seller's chat is not this seller's customer writing back, and does not empty "Aguardando você". */
    public function test_the_list_waits_on_the_sellers_own_line(): void
    {
        $this->customer->update(['whatsapp_number' => '5520999990001']);
        $this->message($this->ana, 'Ana respondeu', at: now()->subDays(2))->update(['metadata' => ['direction' => 'out']]);
        $this->message($this->bruno, self::THEIRS, at: now()->subHour());

        $this->actingAs($this->ana)->get(route('customers.index'))
            ->assertOk()
            ->assertDontSee('Aguardando você');
    }

    // ------------------------------------------- the customer's words in a task

    public function test_a_tasks_quote_shows_only_to_whoever_may_read_the_message(): void
    {
        $entry = $this->taskFrom($this->message($this->ana, self::OURS));

        $this->actingAs($this->ana)->get(route('customers.show', $this->customer))->customerPanel()
            ->assertOk()
            ->assertSee('Mandar a proposta revisada')
            ->assertSee('Quero a proposta até sexta');

        $this->actingAs($this->bruno)->get(route('customers.show', $this->customer))->customerPanel()
            ->assertOk()
            ->assertSee('Mandar a proposta revisada')
            ->assertDontSee('Quero a proposta até sexta');

        $this->assertSame('Mandar a proposta revisada', $entry->descriptionFor($this->bruno));
    }

    public function test_the_team_calendar_leaves_the_quote_out(): void
    {
        $entry = $this->taskFrom($this->message($this->ana, self::OURS));

        // The week the task is in, not today's: the task is due tomorrow, and
        // on a Sunday tomorrow is the next week's Monday.
        $this->actingAs($this->bruno)->get(route('calendar.index', ['filter' => ['scope' => 'team', 'week' => $entry->due_date->toDateString()]]))
            ->assertOk()
            ->assertSee('Mandar a proposta revisada')
            ->assertDontSee('Quero a proposta até sexta');
    }

    /** Saving a task whose quote they were not shown does not erase it for whoever may read it. */
    public function test_editing_a_task_without_seeing_the_quote_keeps_it(): void
    {
        $entry = $this->taskFrom($this->message($this->ana, self::OURS));

        $this->actingAs($this->bruno)->putJson(route('customers.agenda.update', [$this->customer, $entry]), [
            'title' => 'Mandar a proposta revisada',
            'description' => 'Mandar a proposta revisada com desconto',
            'due_date' => today()->addDay()->toDateString(),
        ])->assertOk();

        $this->assertSame("Mandar a proposta revisada com desconto\n\n“Quero a proposta até sexta”", $entry->refresh()->description);
    }

    /** A task somebody wrote by hand is theirs to word, quotes and all. */
    public function test_a_task_written_by_hand_is_shown_whole(): void
    {
        $entry = AgendaEntry::create([
            'customer_id' => $this->customer->id, 'kind' => AgendaEntryKind::Task, 'title' => 'Ligar',
            'description' => 'Ele disse “só depois do feriado”', 'source' => AgendaEntrySource::Manual,
            'due_date' => today()->addDay(),
        ]);

        $this->assertSame('Ele disse “só depois do feriado”', $entry->descriptionFor($this->bruno));
    }

    private function taskFrom(Interaction $message): AgendaEntry
    {
        return AgendaEntry::create([
            'customer_id' => $this->customer->id,
            'kind' => AgendaEntryKind::Task,
            'title' => 'Mandar a proposta revisada',
            'description' => "Mandar a proposta revisada\n\n“Quero a proposta até sexta”",
            'source' => AgendaEntrySource::Auto,
            'interaction_id' => $message->id,
            'due_date' => today()->addDay(),
        ]);
    }

    private function message(User $line, string $content, ?\DateTimeInterface $at = null, InteractionType $type = InteractionType::WhatsApp): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id,
            'user_id' => $line->id,
            'type' => $type,
            'content' => $content,
            'occurred_at' => $at ?? now()->subHour(),
            'metadata' => $type === InteractionType::WhatsApp
                ? ['direction' => 'in']
                : ['source' => Interaction::SOURCE_MANUAL],
        ]);
    }
}
