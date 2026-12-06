<?php

namespace Tests\Feature;

use App\Actions\Assistant\Commands\AskCommand;
use App\Ai\TunedAgent;
use App\Enums\AssistantIntent;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Services\Assistant\IntentClassifier;
use App\Services\Customers\CustomerAnswerService;
use App\Support\Assistant\CommandRegistry;
use ReflectionClass;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Asking about a customer in your own words.
 *
 * The half of the channel that has no fixed shape — and the one that has to
 * keep its hands off the other half's job, which is why the split is tested
 * here as well as the answering.
 */
class AssistantQuestionTest extends TestCase
{
    use DrivesTheAssistant, RefreshesTenantDatabase;

    public function test_it_answers_a_question_out_of_the_record(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Ana Prado');
        $this->interaction($customer, now()->subDays(3));

        $this->fakeQuestion(
            'o que a ana achou do preço?',
            ['answer' => 'Ela achou caro: "esse valor ficou bem acima do que eu tinha em mente".', 'found' => true, 'message' => 1],
        );

        $reply = $this->deliver($seller, 'o que a ana achou do preço?');

        $this->assertStringContainsString('Sobre Ana Prado', $reply);
        $this->assertStringContainsString('bem acima do que eu tinha em mente', $reply);
        $this->assertStringNotContainsString('não está no registro', $reply);
    }

    /**
     * The caveat goes above the answer, not below it: read after two sentences
     * of prose, it arrives once the prose has been believed — and a sentence
     * invented about a customer is one somebody repeats back *to* that customer.
     */
    public function test_what_the_record_does_not_say_is_flagged_before_it_is_read(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Ana Prado');
        $this->interaction($customer, now()->subDays(3));

        $this->fakeQuestion(
            'ela chegou a falar de prazo de entrega?',
            ['answer' => 'Prazo de entrega não aparece em nenhuma mensagem. O que ela comentou foi o preço.', 'found' => false],
        );

        $reply = $this->deliver($seller, 'ela chegou a falar de prazo de entrega?');

        $this->assertStringContainsString('não está no registro', $reply);
        $this->assertLessThan(
            mb_strpos($reply, 'Prazo de entrega não aparece'),
            mb_strpos($reply, 'não está no registro'),
        );
    }

    /**
     * A model that forgets the field has not asserted that it found anything.
     */
    public function test_a_missing_found_flag_reads_as_not_found(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'Ana Prado');

        $this->fakeQuestion('e aí, o que ela falou?', ['answer' => 'Alguma coisa sobre o pedido.']);

        $this->assertStringContainsString('não está no registro', $this->deliver($seller, 'e aí, o que ela falou?'));
    }

    /**
     * The question is carried on the offer, so choosing between two people of
     * the same name does not lose what was asked.
     */
    public function test_the_question_survives_being_asked_which_customer(): void
    {
        $seller = $this->pairedSeller();
        // Both get history: whichever the list resolves to first is the one
        // whose dossier gets built, and the fake queue has to match.
        $this->interaction($this->customer($seller, 'Marcos Aurélio Pinto'), now()->subDays(2));
        $this->interaction($this->customer($seller, 'Marcos Nogueira'), now()->subDays(2));

        $this->fakeQuestion(
            'o que o marcos achou do preço?',
            ['answer' => 'Achou caro.', 'found' => true],
            name: 'Marcos',
        );

        $this->assertStringContainsString('Achei mais de um', $this->deliver($seller, 'o que o marcos achou do preço?'));

        $reply = $this->deliver($seller, '1');

        $this->assertStringContainsString('Sobre Marcos', $reply);
        $this->assertStringContainsString('Achou caro', $reply);
    }

    /**
     * A question nothing could be read out of costs no model call.
     */
    public function test_a_question_without_a_question_asks_again(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'Ana Prado');

        // Only the classifier answers. Anything reaching the answering service
        // would find the queue empty.
        TunedAgent::fake([json_encode([
            'intent' => 'pergunta', 'customer_name' => 'Ana', 'payload' => null,
        ])]);

        $this->assertStringContainsString('não peguei a pergunta', $this->deliver($seller, 'ana ???'));
    }

    /**
     * "Ele chegou a falar de prazo?" — the shape a second question actually
     * takes, with a pronoun where the name was.
     *
     * The classifier is handed one message at a time and structurally cannot
     * see the previous one, so it answers with a null name and PHP fills it in
     * from the subject the last reply left behind. Against a real model the
     * first version of the instructions refused this outright — told a question
     * requires a customer, it read "requires a name in the message" and sent
     * every pronoun to the help menu.
     */
    public function test_a_follow_up_question_inherits_the_customer_being_discussed(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Ana Prado');
        $this->interaction($customer, now()->subDays(3));

        TunedAgent::fake([
            json_encode(['intent' => 'pergunta', 'customer_name' => 'Ana', 'payload' => 'o que ela achou do preço?']),
            json_encode(['answer' => 'Achou caro.', 'found' => true]),
            // No name this time, exactly as a real classifier answers it.
            json_encode(['intent' => 'pergunta', 'customer_name' => null, 'payload' => 'ele chegou a falar de prazo?']),
            json_encode(['answer' => 'Prazo não aparece em nenhuma mensagem.', 'found' => false]),
        ]);

        $this->deliver($seller, 'o que a ana achou do preço?');

        $reply = $this->deliver($seller, 'ele chegou a falar de prazo?');

        $this->assertStringContainsString('Sobre Ana Prado', $reply);
        $this->assertStringContainsString('Prazo não aparece', $reply);
    }

    // ------------------------------------------------- the split with advice

    /**
     * "O que eu faço" and "o que ela achou" are two different questions with
     * two different owners, and the classifier is where that is decided.
     *
     * Asserted against the instructions themselves rather than against a faked
     * answer, because a fake classifier says whatever the test puts in its
     * mouth — the thing that can actually rot here is the wording that teaches
     * the split, and its failure is silent: every "vale a pena insistir?" would
     * quietly become a factual question and be answered with a shrug.
     */
    public function test_the_classifier_is_told_that_asking_what_to_do_is_not_a_question(): void
    {
        $instructions = (new ReflectionClass(IntentClassifier::class))->getConstant('INSTRUCTIONS');

        $this->assertStringContainsString('se vale a pena ligar ou insistir', $instructions);
        $this->assertStringContainsString('"pergunta" x "proximo_passo": quer saber o que FAZER', $instructions);
        $this->assertStringContainsString('mas o nome NÃO precisa estar na mensagem', $instructions);
    }

    /**
     * And the answering side is told the same thing from the other direction,
     * so a question that turns out to be a request for advice does not get one
     * anyway.
     */
    public function test_the_answering_service_is_told_not_to_recommend(): void
    {
        $instructions = (new ReflectionClass(CustomerAnswerService::class))
            ->getConstant('INSTRUCTIONS');

        $this->assertStringContainsString('You do not recommend anything', $instructions);
    }

    public function test_a_question_is_a_read_and_never_a_write(): void
    {
        $this->assertFalse(AssistantIntent::Question->writes());
        $this->assertSame('view', AssistantIntent::Question->ability());
        $this->assertTrue(AssistantIntent::Question->needsCustomer());

        // One table, like every other read: the words it needs travel as an
        // argument rather than as a second way in.
        $this->assertInstanceOf(
            AskCommand::class,
            app(CommandRegistry::class)->for(AssistantIntent::Question),
        );
    }

    private function interaction(Customer $customer, \DateTimeInterface $at): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Esse valor ficou bem acima do que eu tinha em mente.',
            'occurred_at' => $at,
            'metadata' => ['direction' => 'in'],
        ]);
    }

    /**
     * The classifier's answer, then the question's — and nothing between them.
     *
     * `CustomerAnswerService` reads the dossier with `refresh: false`: it runs
     * inside this job's 60 seconds and cannot spend them re-reading the
     * conversation first. A third response here would be a stub nothing
     * consumes, which is how the next fake in the queue ends up answering the
     * wrong question.
     *
     * @param  array<string, mixed>  $answer
     */
    private function fakeQuestion(string $question, array $answer, string $name = 'Ana'): void
    {
        TunedAgent::fake([
            json_encode(['intent' => 'pergunta', 'customer_name' => $name, 'payload' => $question]),
            json_encode($answer),
        ]);
    }
}
