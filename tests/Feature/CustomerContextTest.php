<?php

namespace Tests\Feature;

use App\Enums\DealValueSource;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Customers\Dossier;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What every prompt about one customer is built from (`Dossier::context()`).
 *
 * The messages are printed once, numbered, with their author, and the numbers
 * are the ones a caller maps citations back through. Before, the dossier
 * listed them unnumbered and authorless and each caller appended its own
 * numbered copy — so the model read the same message twice, once without
 * knowing who wrote it.
 */
class CustomerContextTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_every_message_appears_once_with_its_author(): void
    {
        $customer = $this->customer();
        $deal = Deal::start($customer, ['user_id' => $customer->assigned_to, 'title' => 'Site novo']);

        $this->message($customer, 'Pode me mandar o orçamento do site?', 'in', 5, $deal);
        $this->message($customer, 'Mando amanhã cedo.', 'out', 4, $deal);
        $this->message($customer, 'Liguei, ele quer fechar em janeiro.', null, 3);
        $this->message($customer, 'Obrigado!', 'in', 1);

        // The tail asks for the newest messages, which are also in the
        // general and deal buckets: the union must not print them twice.
        $context = app(Dossier::class)->context($customer, refresh: false, tail: 10);

        foreach (['Pode me mandar o orçamento do site?', 'Mando amanhã cedo.', 'Liguei, ele quer fechar em janeiro.', 'Obrigado!'] as $content) {
            $this->assertSame(1, substr_count($context->text, $content), $content);
        }

        $this->assertStringContainsString('(WhatsApp, cliente · Site novo) Pode me mandar', $context->text);
        $this->assertStringContainsString('(WhatsApp, vendedor · Site novo) Mando amanhã', $context->text);
        $this->assertStringContainsString('(Ligação, registro) Liguei', $context->text);
        $this->assertCount(4, $context->messages);
    }

    /**
     * A caller cites `[n]` from the list the model read, oldest first, across
     * the general and per-deal messages alike.
     */
    public function test_a_citation_maps_to_the_line_it_names(): void
    {
        $customer = $this->customer();
        $deal = Deal::start($customer, ['user_id' => $customer->assigned_to, 'title' => 'Site novo']);

        $oldest = $this->message($customer, 'Primeira mensagem.', 'in', 6);
        $inDeal = $this->message($customer, 'Sobre o site.', 'in', 5, $deal);
        $this->message($customer, 'Última.', 'in', 1);

        $context = app(Dossier::class)->context($customer, refresh: false);

        $this->assertStringContainsString('[2] [', $context->text);
        $this->assertSame($oldest->id, $context->interactionId(1));
        $this->assertSame($inDeal->id, $context->interactionId(2));
        $this->assertNull($context->interactionId(4));
        $this->assertNull($context->interactionId('dois'));
    }

    /**
     * Counting messages bounds nothing when one is a transcribed ten-minute
     * audio. The oldest go first, the newest never, and the prompt says it
     * was cut instead of implying it read everything.
     */
    public function test_a_list_over_budget_drops_the_oldest_and_says_so(): void
    {
        $customer = $this->customer();
        $long = str_repeat('palavra ', (int) (Dossier::MESSAGE_BUDGET_CHARS / 8 / 3) + 10);

        foreach (range(14, 1) as $daysAgo) {
            $this->message($customer, "Mensagem de {$daysAgo} dias. ".($daysAgo > 10 ? $long : ''), 'in', $daysAgo);
        }

        $context = app(Dossier::class)->context($customer, refresh: false);

        $this->assertStringContainsString('ficaram de fora por tamanho', $context->text);
        $this->assertStringNotContainsString('Mensagem de 14 dias.', $context->text);
        $this->assertStringContainsString('Mensagem de 1 dias.', $context->text);
        $this->assertStringContainsString('Mensagem de 10 dias.', $context->text);
        $this->assertLessThanOrEqual(
            Dossier::MESSAGE_BUDGET_CHARS,
            $context->messages->sum(fn (Interaction $message) => mb_strlen($message->content)),
        );
    }

    /**
     * An extracted value is as likely to be the competitor's price as ours, so
     * only a stated one reaches the prompt.
     */
    public function test_only_a_stated_value_is_printed(): void
    {
        $customer = $this->customer();

        $extracted = Deal::start($customer, ['user_id' => $customer->assigned_to, 'title' => 'Plano anual']);
        $extracted->priceAt(1_200_000, DealValueSource::Extracted);

        $informed = Deal::start($customer, ['user_id' => $customer->assigned_to, 'title' => 'Manutenção']);
        $informed->priceAt(350_000, DealValueSource::Informed);

        $text = app(Dossier::class)->for($customer->fresh(), refresh: false);

        $this->assertStringContainsString('Valor: R$ 3.500,00', $text);
        $this->assertStringNotContainsString('12.000', $text);
    }

    /**
     * Carbon 3's `diffInDays()` returns a float, and "Aberto há 70.0048 dias"
     * reached the prompt of the narrative gate's corpus (2026-11-12).
     */
    public function test_a_deals_age_is_printed_in_whole_days(): void
    {
        $customer = $this->customer();

        Deal::start($customer, ['user_id' => $customer->assigned_to, 'title' => 'Plano anual', 'opened_at' => now()->subDays(70)->subMinutes(7)]);

        $text = app(Dossier::class)->for($customer->fresh(), refresh: false);

        $this->assertStringContainsString('Aberto há 70 dias.', $text);
        $this->assertDoesNotMatchRegularExpression('/há \d+\.\d+ dias/', $text);
    }

    // ------------------------------------------------------------------ setup

    private function customer(): Customer
    {
        $owner = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        Tenancy::useId($owner->organization_id);

        return Customer::create([
            'name' => 'Marina Duarte',
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }

    private function message(Customer $customer, string $content, ?string $direction, int $daysAgo, ?Deal $deal = null): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'deal_id' => $deal?->id,
            'type' => $direction ? InteractionType::WhatsApp : InteractionType::Call,
            'content' => $content,
            'occurred_at' => now()->subDays($daysAgo),
            'metadata' => $direction ? ['direction' => $direction] : [],
        ]);
    }
}
