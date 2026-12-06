<?php

namespace Tests\Feature;

use App\Actions\Assistant\Commands\ConversationSummaryCommand;
use App\Ai\TunedAgent;
use App\Enums\HighlightKind;
use App\Enums\InteractionType;
use App\Enums\RecommendationVerdict;
use App\Models\ConversationHighlight;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Customers\Dossier;
use App\Services\Customers\RecommendationService;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Highlights are the one answer to "what did this customer push back on, who
 * decides, what is the deadline" — for the prompts and the assistant as much as
 * for the screens. The rolling read's `objections` list used to answer it for
 * them, unchecked and never ageing, so a "Não é isso" on the screen left every
 * prompt still saying it (AGENTS.md, "Highlights").
 */
class HighlightReadersTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $seller;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-05 14:30:00'));

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create(), 'name' => 'Ana Souza']);
        Tenancy::useId($this->seller->organization_id);

        $this->customer = Customer::create(['name' => 'Marcos Silva', 'assigned_to' => $this->seller->id, 'created_by' => $this->seller->id]);
    }

    // ------------------------------------------------------------ the dossier

    public function test_the_dossier_carries_current_highlights_with_their_days_and_quote(): void
    {
        $price = $this->inbound('Achei caro, sinceramente.', Carbon::parse('2026-11-02 10:00'));
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $price);

        $deadline = $this->inbound('Preciso receber antes do dia 20.', Carbon::parse('2026-11-01 10:00'));
        $this->write(HighlightKind::Timing, 'Precisa receber antes do dia 20', 'Preciso receber antes do dia 20', $deadline, dueOn: '2026-11-20');

        $this->assertStringContainsString(
            "Destaques das conversas (os mais recentes primeiro):\n"
            ."- Atenção, dito em 02/11: Achou caro — \"Achei caro\"\n"
            .'- Prazo, dito em 01/11, para 20/11: Precisa receber antes do dia 20 — "Preciso receber antes do dia 20"',
            $this->dossier(),
        );
    }

    /**
     * The point of the change: what the seller corrected, what a later
     * message answered and what went stale leave the prompt along with the
     * screen — and a summary written before the change, still carrying its
     * list, puts none of it back.
     */
    public function test_the_dossier_leaves_out_what_no_longer_counts_and_the_old_list(): void
    {
        $old = $this->inbound('Achei a entrega demorada demais.', now()->subDays(40));
        $this->write(HighlightKind::Objection, 'Achou a entrega demorada', 'Achei a entrega demorada demais', $old);

        $wrong = $this->inbound('O concorrente cobra menos que vocês.', now()->subDays(2));
        $this->write(HighlightKind::Objection, 'Concorrente cobra menos', 'O concorrente cobra menos', $wrong)->delete();

        $answered = $this->inbound('Achei caro o plano anual.', now()->subDays(3));
        $this->write(HighlightKind::Objection, 'Achou caro o plano anual', 'Achei caro o plano anual', $answered)
            ->update(['resolved_at' => now()->subDay()]);

        $this->inbound('Fechado, pode mandar o contrato.', now()->subDay());

        $this->insight(['summary' => 'Negociou o plano anual.', 'topics' => ['Plano anual'], 'objections' => ['Achou caro'], 'tone' => 'direto']);

        $dossier = $this->dossier();

        $this->assertStringContainsString('Tom: direto', $dossier);
        $this->assertStringNotContainsString('Destaques das conversas', $dossier);
        $this->assertStringNotContainsString('Objeções', $dossier);
        $this->assertStringNotContainsString('Achou', $dossier);
        $this->assertStringNotContainsString('Concorrente cobra menos', $dossier);
    }

    /** "Decisão" never leaves the current set; one busy week of "Atenção" must not push it out. */
    public function test_the_newest_few_per_kind_so_a_busy_week_cannot_push_out_who_decides(): void
    {
        $signer = $this->inbound('Quem assina é o Rogério, nosso diretor.', now()->subDays(60));
        $this->write(HighlightKind::DecisionMaker, 'O diretor Rogério assina', 'Quem assina é o Rogério', $signer);

        foreach (range(ConversationHighlight::SHOWN_PER_KIND + 1, 1) as $daysAgo) {
            $message = $this->inbound("Achei caro o item {$daysAgo}.", now()->subDays($daysAgo));
            $this->write(HighlightKind::Objection, "Objeção de {$daysAgo} dias", "Achei caro o item {$daysAgo}", $message);
        }

        $dossier = $this->dossier();

        $this->assertStringContainsString('Decisão, dito em', $dossier);
        $this->assertStringContainsString('Objeção de 1 dias', $dossier);
        $this->assertStringContainsString('Objeção de '.ConversationHighlight::SHOWN_PER_KIND.' dias', $dossier);
        $this->assertStringNotContainsString('Objeção de '.(ConversationHighlight::SHOWN_PER_KIND + 1).' dias', $dossier);
    }

    /**
     * Every message worth reading opens a `pending` row, empty, read twenty
     * minutes after the last one. Read as "the latest insight", it hid the
     * summary on record for exactly the stretch after the customer wrote.
     */
    public function test_a_read_on_its_way_does_not_hide_the_one_on_record(): void
    {
        $this->inbound('Pode me mandar a proposta?', now()->subHour());
        $this->insight(['summary' => 'Pediu a proposta.', 'topics' => ['Proposta'], 'tone' => 'curto e direto']);
        ConversationInsight::create(['customer_id' => $this->customer->id, 'status' => 'pending', 'content' => null]);

        $this->assertStringContainsString('Tom: curto e direto', $this->dossier());
        $this->assertStringContainsString('Pediu a proposta.', $this->summary());
    }

    // ------------------------------------------------------------ the assistant's summary

    /**
     * The line and the day, never the words — not even to the seller who owns
     * the line, since the reply is a WhatsApp thread anybody holding the phone
     * can forward, and the same reply goes to a colleague asking.
     */
    public function test_the_summary_lists_highlights_as_lines_one_per_kind_and_never_the_quote(): void
    {
        $this->insight(['summary' => 'Negociando o plano anual.', 'topics' => ['Plano anual'], 'objections' => ['Achou caro'], 'tone' => 'direto']);

        $older = $this->inbound('O prazo de entrega não serve.', Carbon::parse('2026-10-30 10:00'));
        $this->write(HighlightKind::Objection, 'Prazo de entrega não serve', 'O prazo de entrega não serve', $older);

        $price = $this->inbound('Achei caro, sinceramente.', Carbon::parse('2026-11-02 10:00'));
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $price);

        $signer = $this->inbound('Quem assina é o Rogério, nosso diretor.', Carbon::parse('2026-09-02 10:00'));
        $this->write(HighlightKind::DecisionMaker, 'O diretor Rogério assina', 'Quem assina é o Rogério', $signer);

        $reply = $this->summary();

        $this->assertStringContainsString("*Destaques*\n• Atenção · 02/11 — Achou caro\n• Decisão · 02/09 — O diretor Rogério assina", $reply);
        $this->assertStringNotContainsString('Prazo de entrega não serve', $reply);
        $this->assertStringNotContainsString('Achei caro', $reply);
        $this->assertStringNotContainsString('Objeções', $reply);
    }

    public function test_highlights_alone_still_answer(): void
    {
        $price = $this->inbound('Achei caro, sinceramente.', now()->subDays(2));
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $price);

        $reply = $this->summary();

        $this->assertStringContainsString('*Conversas com Marcos Silva*', $reply);
        $this->assertStringContainsString('Atenção · 03/11 — Achou caro', $reply);
        $this->assertStringNotContainsString('Ainda não tenho leitura', $reply);
    }

    public function test_with_neither_it_still_says_there_is_not_enough_yet(): void
    {
        $this->inbound('Oi!', now()->subHour());

        $this->assertStringContainsString('Ainda não tenho leitura das conversas com o Marcos Silva', $this->summary());
    }

    // ------------------------------------------------------------ the recommendation's cache

    /**
     * "Não é isso" is a correction with no message behind it, so it has to move
     * the key; a highlight the scan writes after the message the reading
     * already saw must not, or the home's card loses a reading somebody paid
     * for.
     */
    public function test_a_not_this_one_renews_the_recommendation_and_a_new_highlight_does_not(): void
    {
        $said = $this->inbound('Achei caro, sinceramente.', now()->subDays(2));
        $service = app(RecommendationService::class);

        TunedAgent::fake([json_encode([
            'verdict' => 'act',
            'because' => 'Ele achou caro e ninguém respondeu.',
            'message' => 1,
            'channel' => 'whatsapp',
            'opening' => 'Marcos, consigo te mostrar o plano semestral.',
            'offer' => null,
            'avoid' => null,
            'until' => null,
        ])]);

        $this->assertSame(RecommendationVerdict::Act, $service->for($this->customer, refresh: false)->verdict);

        $highlight = $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $said);
        $this->assertNotNull($service->cached($this->customer->fresh()));

        $this->travel(1)->minutes();
        $highlight->forceFill(['deleted_by' => $this->seller->id])->save();
        $highlight->delete();

        $this->assertNull($service->cached($this->customer->fresh()));
    }

    // ------------------------------------------------------------ fixtures

    private function dossier(): string
    {
        return app(Dossier::class)->for($this->customer->fresh(), refresh: false);
    }

    private function summary(): string
    {
        return app(ConversationSummaryCommand::class)->handle($this->seller, $this->customer->fresh());
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function insight(array $content): ConversationInsight
    {
        return ConversationInsight::create(['customer_id' => $this->customer->id, 'status' => 'done', 'content' => $content]);
    }

    private function write(HighlightKind $kind, string $text, string $quote, Interaction $said, ?string $dueOn = null): ConversationHighlight
    {
        return ConversationHighlight::create([
            'customer_id' => $said->customer_id,
            'interaction_id' => $said->id,
            'kind' => $kind,
            'text' => $text,
            'quote' => $quote,
            'due_on' => $dueOn,
        ]);
    }

    private function inbound(string $content, Carbon $at): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id,
            'user_id' => $this->seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $at,
            'metadata' => ['direction' => 'in', 'wa_message_id' => 'wamid.'.uniqid()],
        ]);
    }
}
