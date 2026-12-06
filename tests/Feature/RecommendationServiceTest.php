<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\InteractionType;
use App\Enums\RecommendationVerdict;
use App\Models\AgendaEntry;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Customers\RecommendationService;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The feature is only worth having if it can decline.
 *
 * Most of what follows is about the two verdicts that mean silence and the PHP
 * that makes them reachable — a model asked for advice produces advice, so the
 * rules in the prompt are re-applied on the way out and each one is pinned
 * here. The happy path gets one test; the ways an answer is refused get five.
 */
class RecommendationServiceTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_a_customer_with_nothing_on_record_never_reaches_the_model(): void
    {
        TunedAgent::fake([]);

        $recommendation = app(RecommendationService::class)->for($this->customer($this->user()));

        $this->assertSame(RecommendationVerdict::NotEnough, $recommendation->verdict);

        // The saving is the smaller half. This is the emptiest prompt a model
        // can be handed and the one it would answer most confidently.
        TunedAgent::assertNeverPrompted();
    }

    public function test_it_answers_with_a_channel_and_a_line_to_send(): void
    {
        $customer = $this->customerWithHistory();
        $customer->organization->update(['products_services' => 'Plano anual de manutenção.']);

        $this->fakeModel([
            'verdict' => 'act',
            'because' => 'O Marcos pediu a proposta revisada e ninguém respondeu.',
            'message' => 2,
            'channel' => 'whatsapp',
            'opening' => 'Marcos, tudo bem? Terminei a revisão da proposta — te mando agora.',
            'offer' => 'A revisão do plano anual.',
            'avoid' => 'Não abrir com pergunta aberta, ele responde curto.',
        ]);

        $recommendation = app(RecommendationService::class)->for($customer);

        $this->assertSame(RecommendationVerdict::Act, $recommendation->verdict);
        $this->assertSame(InteractionType::WhatsApp, $recommendation->channel);
        $this->assertStringContainsString('Terminei a revisão', $recommendation->opening);
        $this->assertSame('A revisão do plano anual.', $recommendation->offer);

        // The evidence is an id, not a claim: message [2] is the second line of
        // the window the prompt printed, which is oldest-first. `reorder()`,
        // because the relation itself is newest-first.
        $this->assertSame(
            $customer->interactions()->reorder('occurred_at')->pluck('id')[1],
            $recommendation->interactionId,
        );
    }

    /**
     * "Esperar" is a decision, so it keeps its reason and drops everything that
     * would read as a nudge to act anyway.
     */
    public function test_waiting_keeps_what_it_waits_for_and_nothing_else(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel([
            'verdict' => 'wait',
            'because' => 'Ele disse que leva ao comitê e responde depois.',
            'until' => 'depois do comitê de sexta',
            // A model that hedges by filling these in anyway must not have the
            // hedge shown: an opening line under "esperar" is a contradiction
            // the reader resolves by acting.
            'channel' => 'call',
            'opening' => 'Marcos, e aí, saiu alguma coisa?',
        ]);

        $recommendation = app(RecommendationService::class)->for($customer);

        $this->assertSame(RecommendationVerdict::Wait, $recommendation->verdict);
        $this->assertSame('depois do comitê de sexta', $recommendation->until);
        $this->assertNull($recommendation->channel);
        $this->assertNull($recommendation->opening);
    }

    /**
     * The other half of the silence: nothing is pending on our side, nobody
     * named a date, the customer simply has not written back.
     *
     * Separate from "esperar" because the two ask different things of the
     * reader — one is a deadline to respect, the other is a thread that may
     * need reviving later — and against a real model they were being conflated
     * until the instructions said which question decides it.
     */
    public function test_a_thread_waiting_on_the_customer_is_its_own_verdict(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel([
            'verdict' => 'their_move',
            'because' => 'A pergunta foi respondida e não há nada pendente do nosso lado.',
            'message' => 2,
        ]);

        $recommendation = app(RecommendationService::class)->for($customer);

        $this->assertSame(RecommendationVerdict::TheirMove, $recommendation->verdict);
        $this->assertFalse($recommendation->verdict->actionable());
        $this->assertNull($recommendation->opening);
    }

    /**
     * The demotion. Advice that cannot say how to act is the shape of advice
     * without the substance — and it reads as more trustworthy than "sem base"
     * while being worth less.
     */
    public function test_an_act_that_cannot_say_how_is_demoted_but_keeps_its_reading(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel([
            'verdict' => 'act',
            'because' => 'A negociação está aberta há 40 dias sem movimento.',
            'channel' => 'whatsapp',
            'opening' => null,
        ]);

        $recommendation = app(RecommendationService::class)->for($customer);

        $this->assertSame(RecommendationVerdict::NotEnough, $recommendation->verdict);
        $this->assertSame('A negociação está aberta há 40 dias sem movimento.', $recommendation->because);
        $this->assertNull($recommendation->channel);
    }

    /**
     * The prompt says not to invent a product. This is the half that makes it
     * true — a rule enforced only in a prompt is a preference.
     */
    public function test_an_offer_is_dropped_when_the_organization_sells_nothing_on_record(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel($this->actResponse(['offer' => 'O plano Enterprise com 20% de desconto.']));

        $this->assertNull(app(RecommendationService::class)->for($customer)->offer);
    }

    public function test_an_offer_survives_when_the_organization_says_what_it_sells(): void
    {
        $customer = $this->customerWithHistory();
        $customer->organization->update(['products_services' => 'Plano anual de manutenção.']);

        $this->fakeModel($this->actResponse(['offer' => 'O plano anual de manutenção.']));

        $this->assertSame(
            'O plano anual de manutenção.',
            app(RecommendationService::class)->for($customer)->offer,
        );
    }

    public function test_a_citation_out_of_range_is_dropped_rather_than_pointed_somewhere_else(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel($this->actResponse(['message' => 99]));

        $this->assertNull(app(RecommendationService::class)->for($customer)->interactionId);
    }

    public function test_an_invented_verdict_lands_on_sem_base_instead_of_throwing(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel($this->actResponse(['verdict' => 'ligar_agora_mesmo']));

        $this->assertSame(
            RecommendationVerdict::NotEnough,
            app(RecommendationService::class)->for($customer)->verdict,
        );
    }

    public function test_the_prompt_states_the_agenda_and_who_owes_the_next_word(): void
    {
        $customer = $this->customerWithHistory();

        AgendaEntry::create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'created_by' => $customer->assigned_to,
            'title' => 'Enviar a proposta revisada',
            'kind' => AgendaEntryKind::Task,
            'source' => AgendaEntrySource::Manual,
            'done' => false,
        ]);

        $this->fakeModel($this->actResponse());

        app(RecommendationService::class)->for($customer);

        TunedAgent::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, 'não recomende nada disto de novo')
                && str_contains($prompt->prompt, 'Enviar a proposta revisada')
                // Precomputed rather than left to arithmetic over timestamps.
                && str_contains($prompt->prompt, 'O cliente falou por último')
                && str_contains($prompt->agent->instructions, '"Nothing" is one of your available answers');
        });
    }

    /**
     * A customer's own words reach this prompt, so an instruction hidden in one
     * can make the answer wrong. What it cannot do is widen what was read: the
     * text is chosen by PHP, one customer at a time, with no tools and no
     * retrieval anywhere in the call.
     */
    public function test_only_the_customer_asked_about_reaches_the_prompt(): void
    {
        $user = $this->user();
        $customer = $this->customerWithHistory($user);
        $this->customerWithHistory($user, 'Beatriz Nogueira Vasques');

        $this->fakeModel($this->actResponse());

        app(RecommendationService::class)->for($customer);

        TunedAgent::assertPrompted(
            fn ($prompt) => ! str_contains($prompt->prompt, 'Beatriz Nogueira Vasques'),
        );
    }

    /**
     * Nothing stores a recommendation, so the cache is what stops the same
     * question costing a model call every time it is asked — and the
     * fingerprint is what stops it answering after the facts moved.
     */
    public function test_the_answer_is_reused_until_the_record_moves(): void
    {
        $customer = $this->customerWithHistory();

        TunedAgent::fake([
            json_encode($this->insightResponse()),
            json_encode($this->actResponse()),
            json_encode(['verdict' => 'wait', 'because' => 'Depois.', 'until' => 'segunda']),
        ]);

        $service = app(RecommendationService::class);

        $this->assertSame(RecommendationVerdict::Act, $service->for($customer)->verdict);
        $this->assertSame(RecommendationVerdict::Act, $service->for($customer)->verdict);

        // A task written down is a change to what the advice is about, so the
        // fingerprint moves and the next question is asked again.
        AgendaEntry::create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'created_by' => $customer->assigned_to,
            'title' => 'Ligar amanhã',
            'kind' => AgendaEntryKind::Task,
            'source' => AgendaEntrySource::Manual,
            'done' => false,
        ]);

        $this->assertSame(RecommendationVerdict::Wait, $service->for($customer->fresh())->verdict);
    }

    /**
     * The second roast (2026-11-12): "próximo passo" claims the customer, and
     * its reading refreshes the read, which moves the value's key. Were the
     * claim keyed on the read too, a home request arriving meanwhile would
     * find no claim and buy the same reading again.
     */
    public function test_refreshing_the_read_does_not_void_the_claim_it_was_made_under(): void
    {
        $customer = $this->customerWithHistory();
        $service = app(RecommendationService::class);
        $this->assertTrue($service->claim($customer));

        $calls = 0;
        TunedAgent::fake(function () use (&$calls, $service, $customer) {
            $calls++;

            if ($calls === 2) {
                // The home's "Escrever a mensagem", in a web request, while
                // the worker is buying this same reading.
                $this->assertNull($service->cached($customer->fresh()));
                $this->assertFalse($service->claim($customer->fresh()));
            }

            return $calls === 1
                ? json_encode(['summary' => 'Resumo novo.', 'topics' => [], 'tone' => 'direto'])
                : json_encode($this->actResponse());
        });

        $service->for($customer);

        $this->assertSame(2, $calls);
    }

    /**
     * Third round (2026-11-12): the claim is keyed without the read, so a
     * rebuild landing in its five minutes left no value and a claim nobody
     * worked under, and every request was told "já estou escrevendo". Whoever
     * claimed gives it back.
     */
    public function test_a_claim_given_back_lets_the_next_reading_be_asked_for(): void
    {
        $customer = $this->customerWithHistory();
        TunedAgent::fake([json_encode($this->actResponse())]);
        $service = app(RecommendationService::class);

        $this->assertTrue($service->claim($customer));
        $service->for($customer, refresh: false);
        $service->release($customer);

        $this->travel(1)->minutes();
        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'from_scratch' => true,
            'content' => ['summary' => 'Relido do zero.'],
        ]);

        $this->assertNull($service->cached($customer->fresh()));
        $this->assertTrue($service->claim($customer->fresh()));
    }

    /**
     * A read from scratch rewrites the summary with no message behind it, and
     * a correcting note lands in the summary twenty minutes after the note.
     * Either way the reading built on the old summary must stop being served
     * (roast of 2026-11-12, README.md, "One section about the customer").
     */
    public function test_a_new_read_of_the_conversation_moves_the_answer(): void
    {
        $customer = $this->customerWithHistory();

        TunedAgent::fake([
            json_encode($this->insightResponse()),
            json_encode($this->actResponse()),
            json_encode(['verdict' => 'wait', 'because' => 'Depois.', 'until' => 'segunda']),
        ]);

        $service = app(RecommendationService::class);
        $this->assertSame(RecommendationVerdict::Act, $service->for($customer)->verdict);
        $this->assertNotNull($service->cached($customer->fresh()));

        $this->travel(1)->minutes();
        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'from_scratch' => true,
            'content' => ['summary' => 'Resumo corrigido.', 'covered_through_id' => $customer->interactions()->max('id')],
        ]);

        $this->assertNull($service->cached($customer->fresh()));
        $this->assertSame(RecommendationVerdict::Wait, $service->for($customer->fresh(), refresh: false)->verdict);
    }

    // ------------------------------------------------------------------ setup

    /**
     * @param  array<string, mixed>  $response
     */
    private function fakeModel(array $response): void
    {
        // The conversation read runs first — `Dossier` forces it so the advice
        // is never given against a summary that predates this morning.
        TunedAgent::fake([
            json_encode($this->insightResponse()),
            json_encode($response),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function actResponse(array $overrides = []): array
    {
        return array_merge([
            'verdict' => 'act',
            'because' => 'O cliente pediu e ninguém respondeu.',
            'message' => 2,
            'channel' => 'whatsapp',
            'opening' => 'Marcos, terminei a revisão — te mando agora.',
            'offer' => null,
            'avoid' => null,
            'until' => null,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function insightResponse(): array
    {
        return [
            'summary' => 'Pediu a proposta revisada.',
            'topics' => ['Proposta'],
            'tone' => 'curto e direto',
        ];
    }

    private function customerWithHistory(?User $user = null, string $name = 'Marcos Aurélio Pinto'): Customer
    {
        $user ??= $this->user();
        $customer = $this->customer($user, $name);

        Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Boa tarde! Consegue me mandar a proposta revisada?',
            'occurred_at' => now()->subDays(4),
            'metadata' => ['direction' => 'in'],
        ]);

        Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'E aí, saiu a revisão?',
            'occurred_at' => now()->subDays(2),
            'metadata' => ['direction' => 'in'],
        ]);

        return $customer;
    }

    private function customer(User $owner, string $name = 'Marcos Aurélio Pinto'): Customer
    {
        Tenancy::useId($owner->organization_id);

        return Customer::create([
            'name' => $name,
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
