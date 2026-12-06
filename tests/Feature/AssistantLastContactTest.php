<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Quando falei com o Marcos?"
 *
 * The whole point of this command is what it does *not* do. The question has
 * one right answer sitting in a timestamp, so it costs nothing and cannot
 * vary — and through the shortcut table it never reaches a model at all, which
 * is the cheapest an answer gets.
 */
class AssistantLastContactTest extends TestCase
{
    use DrivesTheAssistant, RefreshesTenantDatabase;

    public function test_it_answers_from_the_record_without_asking_a_model(): void
    {
        $this->travelTo(Carbon::parse('2026-09-09 10:00:00'));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');

        $this->message($customer, '2026-08-28 14:00:00', 'Achei meio caro pro nosso orçamento agora.', 'in');
        $this->message($customer, '2026-08-20 09:00:00', 'Segue a proposta.', 'out');

        TunedAgent::fake([]);

        $reply = $this->deliver($seller, 'último contato do Marcos');

        $this->assertStringContainsString('há 12 dias', $reply);
        $this->assertStringContainsString('28/08 (sex)', $reply);
        $this->assertStringContainsString('Achei meio caro', $reply);
        $this->assertStringContainsString('(cliente)', $reply);

        // Not a cheaper model call — no model call.
        TunedAgent::assertNeverPrompted();
    }

    /**
     * "Há 0 dias" is what the arithmetic produces and nobody says.
     */
    public function test_the_two_nearest_days_have_names(): void
    {
        $this->travelTo(Carbon::parse('2026-09-09 18:00:00'));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->message($customer, '2026-09-09 09:00:00', 'Bom dia!', 'in');

        $this->assertStringContainsString('hoje', $this->deliver($seller, 'último contato do Marcos'));

        Interaction::query()->delete();
        $this->message($customer, '2026-09-08 09:00:00', 'Bom dia!', 'in');

        $this->assertStringContainsString('ontem', $this->deliver($seller, 'último contato do Marcos'));
    }

    /**
     * The honest answer a retrieval over a dossier could not give: it would
     * find the nearest paragraph and answer with it.
     */
    public function test_a_customer_nobody_has_spoken_to_is_said_so(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'Marcos Aurélio Pinto');

        TunedAgent::fake([]);

        $this->assertStringContainsString(
            'Nenhuma conversa registrada',
            $this->deliver($seller, 'último contato do Marcos'),
        );

        TunedAgent::assertNeverPrompted();
    }

    /**
     * Both prefixes contain "falei com", and the longer one has to win —
     * otherwise "quando falei com o Marcos" resolves as the summary with a
     * customer named "quando".
     */
    public function test_the_longer_prefix_wins_over_the_summarys(): void
    {
        $this->travelTo(Carbon::parse('2026-09-09 10:00:00'));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->message($customer, '2026-09-05 09:00:00', 'Fechado, pode mandar.', 'in');

        TunedAgent::fake([]);

        $reply = $this->deliver($seller, 'quando falei com o Marcos');

        $this->assertStringContainsString('Última conversa', $reply);
        $this->assertStringNotContainsString('não achei ninguém', mb_strtolower($reply));

        TunedAgent::assertNeverPrompted();
    }

    /**
     * Any member may ask about any customer, so the quote is a reading of the
     * message's words and follows the timeline's rule: the date is everybody's,
     * the words are the line owner's (README, "A message's words are its line owner's").
     */
    public function test_the_quote_is_left_out_for_somebody_whose_line_it_is_not(): void
    {
        $this->travelTo(Carbon::parse('2026-09-09 10:00:00'));

        $seller = $this->pairedSeller();
        $colleague = User::factory()->create(['organization_id' => $seller->organization_id]);
        $customer = $this->customer($colleague, 'Marcos Aurélio Pinto');

        $this->message($customer, '2026-08-28 14:00:00', 'Achei meio caro pro nosso orçamento agora.', 'in');

        $reply = $this->deliver($seller, 'último contato do Marcos');

        $this->assertStringContainsString('há 12 dias', $reply);
        $this->assertStringNotContainsString('Achei meio caro', $reply);
        $this->assertStringNotContainsString('(cliente)', $reply);
    }

    private function message(Customer $customer, string $at, string $content, string $direction): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $at,
            'metadata' => ['direction' => $direction],
        ]);
    }
}
