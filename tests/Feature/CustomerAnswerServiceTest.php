<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Customers\CustomerAnswerService;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

class CustomerAnswerServiceTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_the_answer_points_at_the_message_it_rests_on(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel(['answer' => 'Ela achou caro.', 'found' => true, 'message' => 2]);

        $answer = app(CustomerAnswerService::class)->ask($customer, 'o que ela achou do preço?');

        $this->assertTrue($answer->found);
        $this->assertSame(
            $customer->interactions()->reorder('occurred_at')->pluck('id')[1],
            $answer->interactionId,
        );
    }

    public function test_a_citation_out_of_range_is_dropped(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel(['answer' => 'Achou caro.', 'found' => true, 'message' => 99]);

        $this->assertNull(app(CustomerAnswerService::class)->ask($customer, 'e o preço?')->interactionId);
    }

    /**
     * An empty answer is a failed call, not a finding.
     *
     * Reporting it as "isso não está registrado" would be a claim about the
     * customer's record made on the strength of a model returning nothing.
     */
    public function test_an_empty_answer_is_not_reported_as_an_absence(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel(['answer' => '', 'found' => true]);

        $answer = app(CustomerAnswerService::class)->ask($customer, 'e o preço?');

        $this->assertFalse($answer->found);
        $this->assertStringContainsString('Não consegui responder', $answer->text);
    }

    /**
     * The question goes last, behind a rule, after the whole record.
     *
     * Everything above it is a transcript of what other people said; this line
     * is the only part of the prompt addressed to the model. Putting the record
     * first is what keeps a customer's message from reading like part of the
     * question being asked.
     */
    public function test_the_question_is_fenced_off_at_the_end_of_the_record(): void
    {
        $customer = $this->customerWithHistory();

        $this->fakeModel(['answer' => 'Sim.', 'found' => true]);

        app(CustomerAnswerService::class)->ask($customer, 'ela falou de prazo?');

        TunedAgent::assertPrompted(function ($prompt) {
            $fence = mb_strpos($prompt->prompt, "---\nPergunta do vendedor: ela falou de prazo?");

            return $fence !== false
                && $fence > mb_strpos($prompt->prompt, 'Mensagens (mais antigas primeiro')
                && str_contains($prompt->agent->instructions, 'You do not recommend anything');
        });
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function fakeModel(array $answer): void
    {
        // One response, not two. This service reads the dossier with
        // `refresh: false` — it runs inside `HandleAssistantCommand`'s 60
        // seconds and cannot spend them on the conversation re-read first — so
        // its own call is the only one made.
        TunedAgent::fake([json_encode($answer)])->preventStrayPrompts();
    }

    private function customerWithHistory(): Customer
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        Tenancy::useId($user->organization_id);

        $customer = Customer::create([
            'name' => 'Ana Prado',
            'assigned_to' => $user->id,
            'created_by' => $user->id,
        ]);

        foreach ([[5, 'Bom dia! Chegou a proposta?'], [2, 'Esse valor ficou bem acima do que eu esperava.']] as [$days, $content]) {
            Interaction::create([
                'customer_id' => $customer->id,
                'user_id' => $customer->assigned_to,
                'type' => InteractionType::WhatsApp,
                'content' => $content,
                'occurred_at' => now()->subDays($days),
                'metadata' => ['direction' => 'in'],
            ]);
        }

        return $customer;
    }
}
