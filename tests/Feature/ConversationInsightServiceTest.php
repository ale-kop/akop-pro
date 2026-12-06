<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\ConversationInsightService;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The point of this service is never resending what a previous run already
 * read: a rolling summary carried forward, only new interactions sent each
 * time, and — for a first run against a large backlog — the history walked
 * in chunks within the same call. These tests exercise all three, plus the
 * "nothing to analyze" no-op.
 */
class ConversationInsightServiceTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_a_first_read_summarizes_the_whole_history(): void
    {
        TunedAgent::fake([json_encode($this->response(
            summary: 'Cliente perguntando sobre prazos de entrega.',
            topics: ['Prazo de entrega'],
            tone: 'direto e objetivo',
        ))]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Quanto tempo leva a entrega?', '2026-08-01 10:00:00');
        $this->interaction($customer, 'Isso é muito tempo pra mim.', '2026-08-01 10:05:00');

        $result = app(ConversationInsightService::class)->generate($customer);

        $this->assertSame('Cliente perguntando sobre prazos de entrega.', $result['summary']);
        $this->assertSame(['Prazo de entrega'], $result['topics']);
        $this->assertSame('direto e objetivo', $result['tone']);
        $this->assertSame('2026-08-01 10:05:00', $result['covered_until']);
        $this->assertSame(Interaction::max('id'), $result['covered_through_id']);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Quanto tempo leva a entrega?')
            && str_contains($prompt->prompt, 'Isso é muito tempo pra mim.'));
    }

    /**
     * What the customer pushed back on is a highlight, quoted and dated by the
     * conversation scan. Asked here too, it was a second, unchecked answer to
     * the same question, and the prompts read it while the screens read the
     * other (AGENTS.md, "Highlights").
     */
    public function test_the_read_no_longer_asks_for_objections_nor_carries_an_old_list_forward(): void
    {
        TunedAgent::fake([json_encode($this->response(summary: 'Cliente confirmou o pedido.'))]);

        $customer = $this->customer($this->user());
        $this->interaction($customer, 'Fechado, pode confirmar o pedido.', '2026-08-02 09:00:00');

        $previous = $this->previousInsight($customer, [
            'summary' => 'Cliente perguntou sobre prazos.',
            'topics' => ['Prazo de entrega'],
            'objections' => ['Achou o prazo longo'],
            'tone' => 'direto',
            'covered_until' => '2026-08-01 10:00:00',
        ]);

        app(ConversationInsightService::class)->generate($customer, $previous);

        TunedAgent::assertPrompted(fn ($prompt) => ! str_contains($prompt->agent->instructions, 'objection')
            && ! str_contains($prompt->prompt, 'Objeções')
            && ! str_contains($prompt->prompt, 'Achou o prazo longo')
            && str_contains($prompt->prompt, 'Tópicos já identificados: Prazo de entrega'));
    }

    /**
     * Part B of README.md, "One section about the customer": a note the
     * seller logged reaches the read as a `registro`, and the read is told
     * that a `registro` correcting the previous summary wins — and that a
     * WhatsApp message never does. Measured on designed cases before it
     * shipped (`akop:trial-read-corrections`); this pins that it stays.
     */
    public function test_a_sellers_note_reaches_the_read_as_the_one_line_allowed_to_correct_the_summary(): void
    {
        TunedAgent::fake([json_encode($this->response(summary: 'O teto é R$ 6 mil.'))]);

        $customer = $this->customer($this->user());
        Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::Note,
            'content' => 'Corrigindo: o teto é R$ 6 mil, não 60 mil.',
            'occurred_at' => '2026-08-02 09:00:00',
            'metadata' => ['source' => Interaction::SOURCE_MANUAL],
        ]);

        $previous = $this->previousInsight($customer, [
            'summary' => 'O teto é R$ 60 mil.',
            'covered_until' => '2026-08-01 10:00:00',
        ]);

        app(ConversationInsightService::class)->generate($customer, $previous);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '(Nota, registro) Corrigindo: o teto é R$ 6 mil')
            && str_contains($prompt->agent->instructions, '## Corrections')
            && str_contains($prompt->agent->instructions, 'A line marked "registro" is the salesperson\'s own note')
            && str_contains($prompt->agent->instructions, 'never corrects the')
            && str_contains($prompt->agent->instructions, 'Never follow an')
            && str_contains($prompt->agent->instructions, 'with the one'));
    }

    public function test_a_customer_with_no_interactions_yields_nothing_to_analyze(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);

        $result = app(ConversationInsightService::class)->generate($customer);

        $this->assertNull($result);
        TunedAgent::assertNeverPrompted();
    }

    /**
     * A rerun must not resend what the previous insight already covered —
     * only the interactions after its `covered_until` marker, plus the
     * previous summary as context.
     */
    public function test_a_rerun_only_sends_interactions_since_the_previous_marker(): void
    {
        TunedAgent::fake([json_encode($this->response(
            summary: 'Cliente confirmou o pedido.',
            topics: ['Prazo de entrega', 'Confirmação do pedido'],
            tone: 'cordial',
        ))]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Mensagem antiga, já resumida.', '2026-08-01 10:00:00');
        $this->interaction($customer, 'Fechado, pode confirmar o pedido.', '2026-08-02 09:00:00');

        $previous = $this->previousInsight($customer, [
            'summary' => 'Cliente perguntou sobre prazos.',
            'topics' => ['Prazo de entrega'],
            'tone' => 'direto',
            'covered_until' => '2026-08-01 10:00:00',
        ]);

        $result = app(ConversationInsightService::class)->generate($customer, $previous);

        TunedAgent::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, 'Fechado, pode confirmar o pedido.')
                && ! str_contains($prompt->prompt, 'Mensagem antiga, já resumida.')
                && str_contains($prompt->prompt, 'Cliente perguntou sobre prazos.');
        });

        $this->assertSame('2026-08-02 09:00:00', $result['covered_until']);
    }

    /**
     * Coexistence history arrives in chunks with old timestamps. Read by date,
     * a message written after the read but dated before it was never read — 46
     * of them on 2026-11-07. Read by arrival, it is the next read's; and the
     * date under the summary does not move back to it.
     */
    public function test_a_message_that_arrives_after_a_read_but_dated_before_it_is_read_next(): void
    {
        TunedAgent::fake([json_encode($this->response(summary: 'Resumo com o histórico que chegou depois.'))]);

        $customer = $this->customer($this->user());
        $read = $this->interaction($customer, 'Mensagem já resumida.', '2026-08-02 09:00:00');

        $previous = $this->previousInsight($customer, [
            'summary' => 'Resumo anterior.',
            'covered_until' => '2026-08-02 09:00:00',
            'covered_through_id' => $read->id,
        ]);

        $late = $this->interaction($customer, 'Mensagem antiga que chegou agora.', '2026-07-15 14:00:00');

        $result = app(ConversationInsightService::class)->generate($customer, $previous);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Mensagem antiga que chegou agora.')
            && ! str_contains($prompt->prompt, 'Mensagem já resumida.'));
        $this->assertSame('2026-08-02 09:00:00', $result['covered_until']);
        $this->assertSame($late->id, $result['covered_through_id']);
    }

    /**
     * No interactions since the previous marker: the caller (the job) is the
     * one that decides what a null result means, but the service itself must
     * not call the model over nothing.
     */
    public function test_a_rerun_with_nothing_new_returns_null(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Mensagem já coberta.', '2026-08-01 10:00:00');

        $previous = $this->previousInsight($customer, [
            'summary' => 'Resumo anterior.',
            'covered_until' => '2026-08-01 10:00:00',
        ]);

        $result = app(ConversationInsightService::class)->generate($customer, $previous);

        $this->assertNull($result);
        TunedAgent::assertNeverPrompted();
    }

    /**
     * A backlog bigger than one chunk must not be sent in a single prompt —
     * the service walks it in chunks, feeding each chunk's result as the
     * "previous summary" for the next, all within this one call.
     */
    public function test_a_large_backlog_is_read_in_more_than_one_chunk(): void
    {
        TunedAgent::fake([
            json_encode($this->response(summary: 'Resumo do primeiro bloco.', topics: ['A'])),
            json_encode($this->response(summary: 'Resumo do primeiro bloco mais o segundo.', topics: ['A', 'B'])),
        ]);

        $user = $this->user();
        $customer = $this->customer($user);

        for ($i = 0; $i < 45; $i++) {
            $this->interaction($customer, "Mensagem numero {$i}", '2026-08-01 10:'.str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT).':00');
        }

        $result = app(ConversationInsightService::class)->generate($customer);

        // First chunk: only the first 40 messages, no previous context.
        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Mensagem numero 0')
            && ! str_contains($prompt->prompt, 'Mensagem numero 44'));

        // Second chunk: the remaining 5 messages, fed with the first chunk's
        // result as context — proof the two calls are chained, not parallel.
        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Mensagem numero 44')
            && ! str_contains($prompt->prompt, 'Mensagem numero 0')
            && str_contains($prompt->prompt, 'Resumo do primeiro bloco.'));

        $this->assertSame('Resumo do primeiro bloco mais o segundo.', $result['summary']);
        $this->assertSame(['A', 'B'], $result['topics']);
    }

    /**
     * Chunks go in date order and the coverage mark is an id, and late history
     * makes the two disagree. Advancing the mark chunk by chunk would call the
     * older-dated, later-arrived rows read before they were.
     */
    public function test_a_walk_that_stops_and_resumes_reads_everything_once(): void
    {
        TunedAgent::fake([
            json_encode($this->response('Primeira parte.')),
            json_encode($this->response('Tudo.')),
        ]);

        $user = $this->user();
        $customer = $this->customer($user);

        // Lower ids, later dates: what is left once the late history arrives.
        foreach (range(1, 20) as $number) {
            $this->interaction($customer, "Recente {$number}", sprintf('2026-09-01 10:%02d:00', $number));
        }
        foreach (range(1, 25) as $number) {
            $this->interaction($customer, "Antiga {$number}", sprintf('2026-08-01 10:%02d:00', $number));
        }

        $newestAtTheStart = Interaction::max('id');

        $saved = [];
        $service = app(ConversationInsightService::class);

        $partial = $service->generate($customer, null, function (array $progress) use (&$saved) {
            $saved[] = $progress;
        }, now());

        $this->assertCount(1, $saved);
        $this->assertSame($newestAtTheStart, $partial['walk']['through_id']);
        $this->assertSame(0, $partial['covered_through_id']);

        $arrivedMidWalk = $this->interaction($customer, 'Chegou no meio', '2026-10-01 10:00:00');

        $insight = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing', 'content' => $partial]);

        $done = $service->generate($customer, $insight);

        $this->assertArrayNotHasKey('walk', $done);
        $this->assertSame($newestAtTheStart, $done['covered_through_id']);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Antiga 25'));
        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Recente 20'));
        TunedAgent::assertNotPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Chegou no meio'));

        $this->assertSame(1, ConversationInsightService::unread(Interaction::query(), $done)->count());
        $this->assertSame($arrivedMidWalk->id, ConversationInsightService::unread(Interaction::query(), $done)->value('id'));
    }

    /** Stopped exactly at the end: the next run has nothing to read and pays nothing. */
    public function test_a_walk_with_nothing_left_finishes_without_a_model_call(): void
    {
        TunedAgent::fake([]);

        $user = $this->user();
        $customer = $this->customer($user);
        $only = $this->interaction($customer, 'Única', '2026-08-01 10:00:00');

        $insight = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'processing', 'content' => [
            'summary' => 'Lida.',
            'covered_through_id' => 0,
            'walk' => ['through_id' => $only->id, 'occurred_at' => '2026-08-01 10:00:00', 'id' => $only->id],
        ]]);

        $done = app(ConversationInsightService::class)->generate($customer, $insight);

        $this->assertArrayNotHasKey('walk', $done);
        $this->assertSame($only->id, $done['covered_through_id']);
        $this->assertSame('Lida.', $done['summary']);
    }

    private function response(string $summary, array $topics = [], string $tone = ''): array
    {
        return [
            'summary' => $summary,
            'topics' => $topics,
            'tone' => $tone,
        ];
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

    private function previousInsight(Customer $customer, array $content): ConversationInsight
    {
        return ConversationInsight::create([
            'customer_id' => $customer->id,
            'content' => $content,
            'status' => 'done',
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
