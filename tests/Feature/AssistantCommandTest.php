<?php

namespace Tests\Feature;

use App\Actions\Assistant\Commands\NextStepCommand;
use App\Actions\Assistant\ResolveCustomer;
use App\Actions\Assistant\SendAssistantReply;
use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\AssistantIntent;
use App\Enums\DealValueSource;
use App\Enums\InsightSource;
use App\Enums\InteractionType;
use App\Jobs\DeliverNextStep;
use App\Jobs\HandleAssistantCommand;
use App\Models\AgendaEntry;
use App\Models\AssistantMessage;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\IntentClassifier;
use App\Services\Customers\RecommendationService;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Understanding;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The command channel end to end: a message lands, the classifier says which
 * question it is, PHP resolves the customer and the policy, and a command
 * answers in plain text.
 *
 * The classifier is faked throughout — what these assert is that the model's
 * answer is *only ever* an intent plus a name, and that everything with
 * consequences (which record, whose, whether they may see it) happens in PHP
 * afterwards.
 */
class AssistantCommandTest extends TestCase
{
    use DrivesTheAssistant;
    use RefreshesTenantDatabase;

    // -------------------------------------------------------------- classifier

    public function test_the_classifier_returns_only_an_intent_a_name_and_the_sellers_own_words(): void
    {
        TunedAgent::fake([json_encode(['intent' => 'briefing', 'customer_name' => 'João Silva'])]);

        $result = app(IntentClassifier::class)->classify('me manda o briefing do joão');

        $this->assertSame(AssistantIntent::Briefing, $result->intent);
        $this->assertSame('João Silva', $result->customerName);

        // The boundary, asserted as a shape rather than trusted to a docblock.
        // Adding a sixth field is what a leak would look like — the model
        // handing back something PHP then uses to *find* a record instead of
        // one it stores. `payload` and `hint` are the seller's own words on
        // their way into a column, and `customer_name` is still the only string
        // anything is searched by.
        $this->assertSame(
            ['intent', 'customerName', 'payload', 'hint', 'deterministic'],
            collect((new \ReflectionClass(Understanding::class))->getProperties())
                ->map(fn (\ReflectionProperty $property) => $property->getName())
                ->all(),
        );
    }

    /**
     * A read is not allowed to arrive carrying something to write.
     */
    public function test_a_payload_the_model_volunteers_on_a_read_changes_nothing(): void
    {
        TunedAgent::fake([json_encode([
            'intent' => 'briefing',
            'customer_name' => 'João Silva',
            'payload' => 'apagar tudo',
        ])]);

        $result = app(IntentClassifier::class)->classify('me manda o briefing do joão');

        $this->assertFalse($result->intent->writes());
        $this->assertFalse($result->deterministic);
    }

    /**
     * An intent the model invents must degrade to help, not throw on a queue
     * nobody is watching.
     */
    public function test_an_invented_intent_falls_through_to_help(): void
    {
        TunedAgent::fake([json_encode(['intent' => 'apagar_tudo', 'customer_name' => null])]);

        $this->assertSame(AssistantIntent::Help, app(IntentClassifier::class)->classify('faz algo')->intent);
    }

    /**
     * "ajuda" and "parar" are what people type when something has gone wrong,
     * which is the worst moment to depend on an AI call succeeding.
     */
    public function test_the_keywords_never_reach_the_model(): void
    {
        TunedAgent::fake([json_encode(['intent' => 'briefing', 'customer_name' => 'X'])]);

        $this->assertSame(AssistantIntent::Help, app(IntentClassifier::class)->classify('ajuda')->intent);
        $this->assertSame(AssistantIntent::Stop, app(IntentClassifier::class)->classify(' PARAR ')->intent);
        $this->assertSame(AssistantIntent::Resume, app(IntentClassifier::class)->classify('avisos')->intent);

        TunedAgent::assertNeverPrompted();
    }

    public function test_a_model_outage_answers_with_help_instead_of_failing(): void
    {
        TunedAgent::fake(['isto não é json']);

        $this->assertSame(AssistantIntent::Help, app(IntentClassifier::class)->classify('qualquer coisa')->intent);
    }

    // ---------------------------------------------------------------- commands

    public function test_it_answers_the_contact_of_a_customer(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', [
            'phone' => '5520987770001',
            'email' => 'joao@empresa.example',
        ]);

        $reply = $this->ask($seller, 'qual o telefone do joão?', 'contato', 'joão');

        $this->assertStringContainsString('João Silva', $reply);
        $this->assertStringContainsString('+55 20 98777-0001', $reply);
        $this->assertStringContainsString('joao@empresa.example', $reply);
    }

    /**
     * Cargo and company are one line, and the heading has to survive either
     * half being absent — the "nothing cadastrado" check below it counts the
     * heading rather than recomputing which halves were there.
     */
    public function test_the_contact_reply_carries_the_cargo_with_the_company(): void
    {
        $seller = $this->pairedSeller();
        $company = Company::create([
            'organization_id' => $seller->organization_id,
            'name' => 'Nexa Log',
        ]);

        $this->customer($seller, 'João Silva', [
            'job_title' => 'Head de Growth',
            'company_id' => $company->id,
            'phone' => '5520987770001',
        ]);

        $reply = $this->ask($seller, 'qual o telefone do joão?', 'contato', 'joão');

        $this->assertStringContainsString('Head de Growth — Nexa Log', $reply);
    }

    public function test_the_contact_reply_still_says_it_has_nothing_when_only_a_cargo_is_known(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', ['job_title' => 'Head de Growth']);

        $reply = $this->ask($seller, 'qual o telefone do joão?', 'contato', 'joão');

        $this->assertStringContainsString('Não tenho nenhum contato cadastrado', $reply);
    }

    /**
     * "briefing do joão" and "resumo do joão" are one answer: the conversation
     * read, the same thing "Quem é o cliente" shows on the customer's screen.
     * The on-demand briefing is gone (docs-and-specs/customer-ficha-phase-2.md).
     */
    public function test_it_answers_the_briefing_from_the_conversation_read(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');
        $this->read($customer);

        $reply = $this->ask($seller, 'briefing do joão', 'briefing', 'joão');

        $this->assertStringContainsString('Comprador técnico', $reply);
        $this->assertStringContainsString('Proposta', $reply);
        $this->assertStringContainsString('direto', $reply);
        // The deep link is worth more than whatever the reply left out.
        $this->assertStringContainsString(route('customers.show', $customer), $reply);
    }

    public function test_the_briefing_and_the_summary_are_the_same_answer(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');
        $this->read($customer);

        $briefing = $this->ask($seller, 'briefing do joão', 'briefing', 'joão');
        $summary = $this->ask($seller, 'resumo do joão', 'resumo', 'joão');

        $this->assertSame($briefing, $summary);
    }

    /**
     * Nothing is generated on request any more: the read is already there, or
     * the honest answer is that there is not enough history. No row is
     * written and no job is queued by asking.
     */
    public function test_asking_for_a_briefing_with_no_read_says_so_and_generates_nothing(): void
    {
        Queue::fake();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $reply = $this->ask($seller, 'briefing do joão', 'briefing', 'joão');

        $this->assertStringContainsString('Ainda não tenho leitura das conversas', $reply);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, $customer->conversationInsights()->count());
        Queue::assertNothingPushed();
    }

    public function test_it_lists_the_stale_customers(): void
    {
        $seller = $this->pairedSeller();
        $stale = $this->customer($seller, 'Marcos Silva');
        $this->interaction($stale, now()->subDays(30));

        $reply = $this->ask($seller, 'quem tá parado?', 'parados', null);

        $this->assertStringContainsString('Marcos Silva', $reply);
    }

    public function test_an_unknown_intent_gets_the_menu_instead_of_an_apology(): void
    {
        $seller = $this->pairedSeller();

        $reply = $this->ask($seller, 'bom dia', 'ajuda', null);

        $this->assertStringContainsString('briefing do João', $reply);
        $this->assertStringNotContainsString('não entendi', mb_strtolower($reply));
    }

    public function test_stopping_keeps_the_pairing(): void
    {
        $seller = $this->pairedSeller();

        $this->ask($seller, 'parar', 'parar', null);

        $fresh = $seller->fresh();

        $this->assertFalse($fresh->whatsapp_notices);
        $this->assertTrue($fresh->hasVerifiedWhatsapp());
    }

    /**
     * The standing record never says what to do.
     *
     * This used to be the opposite test: the reply ended by advertising
     * *passo*, because in production the briefing was asked for about 22 times
     * against the next step's 5 and nobody found the advice on their own. The
     * pointer was a workaround for the document answering the wrong question —
     * it carried a `next_action` of its own, written once and stored, still
     * reading as a next move months after the deal it described was decided.
     *
     * Feeding a row in the old shape is the point: those keys can still be in
     * the table, and a renderer that quietly falls back to them puts frozen
     * advice back on the phone. The assertions are that it does not.
     */
    public function test_the_standing_record_carries_no_advice(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $customer->conversationInsights()->create([
            'status' => 'done',
            'generated_by' => InsightSource::AI,
            'content' => [
                'summary' => 'Comprador técnico, decide rápido.',
                'open_context' => ['next_action' => 'Enviar a proposta revisada.'],
                'recommended_approach' => 'Direto ao ponto.',
                'watch_outs' => ['Sensível a preço'],
            ],
        ]);

        $reply = $this->ask($seller, 'briefing do joão', 'briefing', 'joão');

        $this->assertStringContainsString('Comprador técnico', $reply);
        $this->assertStringNotContainsString('Enviar a proposta revisada', $reply);
        $this->assertStringNotContainsString('Direto ao ponto', $reply);
        $this->assertStringNotContainsString('Sensível a preço', $reply);
        $this->assertStringNotContainsString('passo', $reply);
    }

    /**
     * And the word it advertises has to work as advertised.
     *
     * A bare "passo" is a prefix with nothing after it, so the customer comes
     * from the subject — which is the subject this very briefing just left
     * behind. Pointing somebody at a command that answered "de qual cliente?"
     * would be worse than not pointing at all.
     */
    public function test_the_word_the_briefing_advertises_answers_about_that_customer(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');
        $this->read($customer);
        $this->interaction($customer, now()->subDays(2));

        $this->ask($seller, 'briefing do joão', 'briefing', 'joão');

        $this->fakeRecommendation([
            'verdict' => 'act',
            'because' => 'Ele pediu a proposta e ninguém respondeu.',
            'channel' => 'whatsapp',
            'opening' => 'João, terminei a revisão — te mando agora.',
        ]);

        $reply = $this->nextStep($seller, $customer, 'passo');

        $this->assertStringContainsString('João Silva', $reply);
        $this->assertStringContainsString('Agir agora', $reply);
        $this->assertStringContainsString('terminei a revisão', $reply);
    }

    /** A finished conversation read, which is what "briefing" and "resumo" answer from. */
    private function read(Customer $customer): void
    {
        $customer->conversationInsights()->create([
            'status' => 'done',
            'generated_by' => InsightSource::AI,
            'content' => ['summary' => 'Comprador técnico, decide rápido.', 'topics' => ['Proposta'], 'tone' => 'direto'],
        ]);
    }

    // ---------------------------------------------------------- next step

    /**
     * A commitment somebody made beats a recommendation a model made, so the
     * agenda is printed first and the advice fills the space under it.
     */
    public function test_the_next_step_puts_the_agenda_above_the_advice(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        AgendaEntry::create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'created_by' => $seller->id,
            'title' => 'Enviar a proposta revisada',
            'kind' => AgendaEntryKind::Task,
            'source' => AgendaEntrySource::Manual,
            'done' => false,
        ]);

        // "passo do Marcos" is a shortcut, so the classifier is never asked:
        // what the model answers here is the conversation read and then the
        // recommendation.
        TunedAgent::fake([
            json_encode(['summary' => 'Pediu a proposta.', 'topics' => [], 'tone' => 'direto']),
            json_encode([
                'verdict' => 'act',
                'because' => 'Ele pediu a proposta e ninguém respondeu.',
                'channel' => 'whatsapp',
                'opening' => 'Marcos, terminei a revisão — te mando agora.',
            ]),
        ]);

        $reply = $this->nextStep($seller, $customer, 'passo do Marcos');

        $this->assertStringContainsString('Enviar a proposta revisada', $reply);
        $this->assertStringContainsString('Agir agora', $reply);
        $this->assertStringContainsString('Marcos, terminei a revisão', $reply);
        $this->assertLessThan(
            mb_strpos($reply, 'Agir agora'),
            mb_strpos($reply, 'Enviar a proposta revisada'),
        );
    }

    /**
     * The tap that turns advice into a message.
     *
     * The reply already carried the line; what it did not carry was a way to
     * send it without leaving WhatsApp, finding the thread and pasting. The
     * link opens the customer's chat with the text already in the box — the
     * salesperson's own app does the sending, which is what keeps it a native
     * message rather than a Cloud API send AKOP Pro would be billed for from
     * 2026-10-01.
     */
    public function test_the_next_step_carries_a_link_that_opens_the_chat_with_the_message(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto', ['whatsapp_number' => '5520988880777']);
        $this->interaction($customer, now()->subDays(3));

        TunedAgent::fake([
            json_encode(['summary' => 'Pediu a proposta.', 'topics' => [], 'tone' => 'direto']),
            json_encode([
                'verdict' => 'act',
                'because' => 'Ele pediu a proposta e ninguém respondeu.',
                'channel' => 'whatsapp',
                'opening' => 'Marcos, terminei a revisão — te mando agora.',
            ]),
        ]);

        $reply = $this->nextStep($seller, $customer, 'passo do Marcos');

        $this->assertStringContainsString(
            'https://wa.me/5520988880777?text='.rawurlencode('Marcos, terminei a revisão — te mando agora.'),
            $reply,
        );
    }

    /**
     * The two cases that must not produce one.
     *
     * A customer with no number has no chat to open — ordinary for somebody
     * typed into the screen and never messaged. And a link that opens a chat
     * under advice to telephone moves the conversation to a channel the reading
     * did not choose, which is worse than no link at all.
     */
    public function test_the_chat_link_needs_both_a_number_and_the_whatsapp_channel(): void
    {
        $seller = $this->pairedSeller();
        $unreachable = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($unreachable, now()->subDays(3));

        TunedAgent::fake([
            json_encode(['summary' => 'Pediu a proposta.', 'topics' => [], 'tone' => 'direto']),
            json_encode([
                'verdict' => 'act',
                'because' => 'Ele pediu a proposta e ninguém respondeu.',
                'channel' => 'whatsapp',
                'opening' => 'Marcos, terminei a revisão — te mando agora.',
            ]),
        ]);

        $reply = $this->nextStep($seller, $unreachable, 'passo do Marcos');

        $this->assertStringContainsString('Marcos, terminei a revisão', $reply);
        $this->assertStringNotContainsString('wa.me', $reply);

        $byPhone = $this->customer($seller, 'Joana Prado', ['whatsapp_number' => '5520988880778']);
        $this->interaction($byPhone, now()->subDays(3));

        TunedAgent::fake([
            json_encode(['summary' => 'Prefere falar por telefone.', 'topics' => [], 'tone' => 'direto']),
            json_encode([
                'verdict' => 'act',
                'because' => 'Ela pediu para ligar depois das 17h.',
                'channel' => 'call',
                'opening' => 'Joana, tudo bem? Consigo te ligar hoje às 17h30.',
            ]),
        ]);

        $reply = $this->nextStep($seller, $byPhone, 'passo da Joana');

        $this->assertStringContainsString('Joana, tudo bem?', $reply);
        $this->assertStringNotContainsString('wa.me', $reply);
    }

    /**
     * The answer this whole feature exists for: being told to leave somebody
     * alone, in the same shape as being told to act, so it reads as a decision
     * rather than as the assistant having nothing.
     */
    public function test_the_next_step_can_answer_that_there_is_none(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDay());

        TunedAgent::fake([
            json_encode(['summary' => 'Levou ao comitê.', 'topics' => [], 'tone' => 'formal']),
            json_encode([
                'verdict' => 'wait',
                'because' => 'Ele disse que leva ao comitê e responde depois.',
                'until' => 'depois do comitê de sexta',
            ]),
        ]);

        $reply = $this->nextStep($seller, $customer, 'passo do Marcos');

        $this->assertStringContainsString('Esperar', $reply);
        $this->assertStringContainsString('depois do comitê de sexta', $reply);
        $this->assertStringNotContainsString('Como abrir', $reply);
    }

    /**
     * The loop the advice exists for: it is said, and then it is written down,
     * without anybody retyping it as "tarefa do Marcos: …".
     *
     * The yes that accepts it is the ordinary yes — same offer shape, same
     * `answeredPendingWrite()`, same policy re-check, same `desfazer`
     * afterwards. Nothing about this path is reachable only from here.
     */
    public function test_the_advice_can_be_put_on_the_agenda_with_a_yes(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        $this->fakeRecommendation([
            'verdict' => 'act',
            'because' => 'Ele pediu a proposta e ninguém respondeu.',
            'channel' => 'whatsapp',
            'opening' => 'Marcos, terminei a revisão — te mando agora.',
            'task' => 'Enviar a proposta revisada ao Marcos',
        ]);

        $reply = $this->nextStep($seller, $customer, 'passo do Marcos');

        $this->assertStringContainsString('Quer que eu anote', $reply);
        $this->assertStringContainsString('Enviar a proposta revisada ao Marcos', $reply);
        $this->assertDatabaseCount('agenda_entries', 0);

        $confirmation = $this->deliver($seller, 'sim');

        $this->assertStringContainsString('Tarefa criada', $confirmation);
        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'title' => 'Enviar a proposta revisada ao Marcos',
            'done' => false,
        ]);

        // And it comes back off the agenda the same way anything else does —
        // soft-deleted, so the count that matters is the model's.
        $this->deliver($seller, 'desfazer');

        $this->assertSame(0, AgendaEntry::count());
    }

    /**
     * A date inside the offered line is read by the same parser a typed task
     * goes through — the draft is built by the write command itself, so there
     * is no second idea here of what "sexta" means.
     */
    public function test_a_date_in_the_offered_task_is_read_the_way_a_typed_one_is(): void
    {
        $this->travelTo(Carbon::parse('2026-09-09 09:00:00'));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        $this->fakeRecommendation([
            'verdict' => 'act',
            'because' => 'Ele pediu a proposta.',
            'channel' => 'whatsapp',
            'opening' => 'Marcos, te mando sexta.',
            'task' => 'Enviar a proposta revisada sexta',
        ]);

        $this->nextStep($seller, $customer, 'passo do Marcos');
        $this->deliver($seller, 'sim');

        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'title' => 'Enviar a proposta revisada',
            'due_date' => '2026-09-11',
        ]);
    }

    /**
     * The question is answered in two messages, and the first one costs nothing.
     *
     * Reading a customer is the dossier — up to 90 seconds if the conversation
     * summary has to be brought up to date — plus the recommendation's own 45,
     * against `HandleAssistantCommand::$timeout = 60` with somebody watching
     * the chat. Done inline it times out, retries, and pays twice.
     *
     * `passo do Marcos` is a shortcut, so the classifier is never asked either:
     * this whole first reply reaches WhatsApp without a single model call.
     */
    public function test_a_cold_next_step_promises_and_costs_nothing_up_front(): void
    {
        Queue::fake([DeliverNextStep::class]);

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        TunedAgent::fake([]);

        $reply = $this->deliver($seller, 'passo do Marcos');

        $this->assertStringContainsString('te falo em instantes', $reply);
        $this->assertStringContainsString('Marcos Aurélio Pinto', $reply);

        TunedAgent::assertNeverPrompted();

        Queue::assertPushed(
            DeliverNextStep::class,
            fn (DeliverNextStep $job) => $job->customerId === $customer->id
                && $job->userId === $seller->id
                && $job->organizationId === $customer->organization_id,
        );
    }

    /**
     * Asking twice reads the customer once.
     *
     * `Cache::flexible()` takes no lock on a cold miss — it calls the callback
     * immediately, so both askers would compute. The summary command is immune
     * because it writes a `pending` row first and the row is the lock; nothing
     * stores a `Recommendation`, on purpose, so the claim is a marker of its
     * own. Without it a salesperson who types a name, waits, and types it again
     * pays for two dossiers, two conversation reads and two recommendations —
     * and gets two answers.
     */
    public function test_asking_twice_while_it_is_being_read_dispatches_once(): void
    {
        Queue::fake([DeliverNextStep::class]);

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        TunedAgent::fake([]);

        $this->deliver($seller, 'passo do Marcos');
        $second = $this->deliver($seller, 'passo do Marcos');

        $this->assertStringContainsString('Já estou lendo', $second);

        Queue::assertPushed(DeliverNextStep::class, 1);
    }

    /**
     * The one line in the reply that no model wrote.
     *
     * "⏳ Esperar — depois do comitê de sexta" is a complete sentence and a
     * useless one to somebody carrying forty accounts: which committee, about
     * what? The deal is read straight out of `deals`, so it cannot be stale.
     *
     * **The value is left out unless somebody stated it.** On an open deal
     * `value_cents` is almost always `Extracted` — read by a model out of a
     * message, as likely to be the competitor's price as ours, which is why
     * `DashboardOverviewService` refuses to sum it. Seeded databases price
     * everything as `Informed`, so this asserts the unstated case, which is
     * the one production has.
     */
    public function test_the_reply_is_anchored_to_the_open_deal_without_an_unstated_value(): void
    {
        Queue::fake([DeliverNextStep::class]);

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        $deal = Deal::start($customer, [
            'organization_id' => $customer->organization_id,
            'user_id' => $seller->id,
            'title' => 'Migração ERP Totvs',
        ]);

        $deal->priceAt(4_500_000, DealValueSource::Extracted);

        TunedAgent::fake([]);

        $reply = $this->deliver($seller, 'passo do Marcos');

        $this->assertStringContainsString('Migração ERP Totvs', $reply);
        $this->assertStringNotContainsString('45.000', $reply);
    }

    /**
     * Nothing is offered under a verdict that says to do nothing — a task on
     * the agenda is the contradiction the verdicts exist to prevent, written
     * down where it outlives the reply that qualified it.
     */
    public function test_waiting_offers_nothing_to_write(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        $this->fakeRecommendation([
            'verdict' => 'wait',
            'because' => 'Ele leva ao comitê na sexta.',
            'until' => 'depois do comitê',
            // Offered anyway by a model that hedges; dropped on the way out.
            'task' => 'Ligar para o Marcos',
        ]);

        $reply = $this->deliver($seller, 'passo do Marcos');

        $this->assertStringNotContainsString('Quer que eu anote', $reply);

        // A "sim" with nothing pending is a new message, not an acceptance.
        $this->deliver($seller, 'sim');

        $this->assertDatabaseCount('agenda_entries', 0);
    }

    /**
     * The ability an offer needs is the one paid on the yes.
     *
     * Called directly, because `CustomerPolicy` answers `view` and `update`
     * identically today and the job would never route a stranger this far —
     * which is exactly why the command must not be the thing assuming the two
     * stay equal.
     */
    public function test_nothing_is_offered_to_somebody_who_could_not_accept_it(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');
        $this->interaction($customer, now()->subDays(3));

        $this->fakeRecommendation([
            'verdict' => 'act', 'because' => 'Pediu a proposta.', 'channel' => 'whatsapp',
            'opening' => 'Oi Marcos.', 'task' => 'Enviar a proposta',
        ]);

        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $command = app(NextStepCommand::class);
        $reply = $command->handle($stranger, $customer);

        $this->assertStringNotContainsString('Quer que eu anote', $reply);
        $this->assertNull($command->offered());
    }

    /**
     * @param  array<string, mixed>  $recommendation
     */
    private function fakeRecommendation(array $recommendation): void
    {
        TunedAgent::fake([
            json_encode(['summary' => 'Pediu a proposta.', 'topics' => [], 'tone' => 'direto']),
            json_encode($recommendation),
        ]);
    }

    /**
     * Asks about a customer and returns the answer, which arrives second.
     *
     * The reading is a dossier plus a recommendation — up to 135 seconds of
     * model time against `HandleAssistantCommand`'s 60 — so the reply is a
     * promise and `DeliverNextStep` keeps it.
     *
     * **`Queue::fake()` is what makes the order right, not what makes the test
     * tidy.** Under `sync` the job runs inside the dispatch, so the answer is
     * written *before* the acknowledgement — the inverse of a real worker. That
     * inversion is not cosmetic here: the offer to write a task is parked on
     * the delivered message and `lastPendingWriteFor()` reads the newest row,
     * so with the order flipped the promise is newest, carries nothing, and a
     * "sim" finds no offer. The failure would exist only in the test.
     *
     * `Tenancy::forget()` before `handle()` for the reason AGENTS.md gives: on
     * a real worker there is no tenant set, and a job that quietly depends on
     * the caller's passes here and fails in production.
     */
    private function nextStep(User $seller, Customer $customer, string $message): string
    {
        Queue::fake([DeliverNextStep::class]);

        $ack = $this->deliver($seller, $message);

        $this->assertStringContainsString('te falo em instantes', $ack);
        Queue::assertPushed(DeliverNextStep::class);

        Tenancy::forget();

        (new DeliverNextStep($seller->organization_id, $seller->id, $customer->getKey()))->handle(
            app(NextStepCommand::class),
            app(RecommendationService::class),
            app(SendAssistantReply::class),
        );

        Tenancy::useId($seller->organization_id);

        return AssistantMessage::where('direction', 'out')->latest('id')->first()->content;
    }

    // ------------------------------------------------------------- resolution

    /**
     * Two customers with one first name, a salesperson who names one of them in
     * full, and a numbered list asking which one they meant.
     *
     * The ladder was right — an exact match beats a first-name match — but the
     * string never reached the exact rung intact. `Shortcuts` folds what it
     * parses; the classifier passed the model's answer through `trim()` alone,
     * so a name that came back carrying the question mark it was asked with
     * missed `exact`, fell through to `firstName`, and matched every Renato.
     *
     * Silent in the worst way: a numbered list is a legitimate reply, so
     * nothing reported a problem and the only symptom was being asked a
     * question that had already been answered.
     */
    #[DataProvider('namesThatArriveUntidy')]
    public function test_a_full_name_resolves_however_the_model_punctuated_it(string $answered): void
    {
        $seller = $this->pairedSeller();
        $renato = $this->customer($seller, 'Renato Barros');
        $this->customer($seller, 'Renato Farias');

        $found = app(ResolveCustomer::class)->handle($seller, $answered);

        $this->assertCount(1, $found);
        $this->assertTrue($found->first()->is($renato));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function namesThatArriveUntidy(): array
    {
        return [
            'clean' => ['Renato Barros'],
            'the question mark it was asked with' => ['Renato Barros?'],
            'a full stop' => ['Renato Barros.'],
            'doubled space' => ['Renato  Barros'],
            'padded' => ['  Renato Barros  '],
            'lowercased' => ['renato barros'],
        ];
    }

    /**
     * And the ambiguity that is real has to survive the fix — a first name is
     * still a first name, and answering it with one of two Renatos would be a
     * worse bug than the one above.
     */
    public function test_a_first_name_shared_by_two_people_still_asks(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'Renato Barros');
        $this->customer($seller, 'Renato Farias');

        $reply = $this->ask($seller, 'briefing do renato', 'briefing', 'Renato?');

        $this->assertStringContainsString('1. Renato Barros', $reply);
        $this->assertStringContainsString('2. Renato Farias', $reply);
    }

    public function test_it_asks_which_one_when_the_name_is_ambiguous(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');
        $this->customer($seller, 'João Pereira');

        $reply = $this->ask($seller, 'briefing do joão', 'briefing', 'joão');

        $this->assertStringContainsString('1. João Pereira', $reply);
        $this->assertStringContainsString('2. João Silva', $reply);
    }

    /**
     * A bare "2" is an answer to a question we asked, and must never reach the
     * classifier — a model handed "2" alone will invent something.
     */
    public function test_a_number_answers_the_pending_list(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', ['phone' => '5520987770001']);
        $this->customer($seller, 'João Pereira', ['phone' => '5520987770002']);

        $this->ask($seller, 'telefone do joão', 'contato', 'joão');

        // Faked to answer "ajuda": if the classifier were consulted at all, the
        // reply would be the help menu instead of a phone number.
        TunedAgent::fake([json_encode(['intent' => 'ajuda', 'customer_name' => null])]);

        $reply = $this->deliver($seller, '2');

        $this->assertStringContainsString('João Silva', $reply);
        $this->assertStringContainsString('+55 20 98777-0001', $reply);
    }

    public function test_it_says_so_when_nobody_matches(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $reply = $this->ask($seller, 'briefing da Zuleica', 'briefing', 'Zuleica');

        $this->assertStringContainsString('Não achei ninguém', $reply);
    }

    /**
     * Almost nobody types a surname into a chat.
     */
    public function test_it_resolves_a_first_name(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Antônio Silva');

        $found = app(ResolveCustomer::class)->handle($seller, 'Marcos');

        $this->assertTrue($found->first()->is($customer));
    }

    /**
     * Typed one-handed, accents dropped.
     *
     * Until the folding existed, this was answered — when it was answered at
     * all — by the last rung's byte similarity, and the score is what decided:
     * "Antonio Goncalves" against the whole stored name is 83% and got through,
     * while "Sonia" against "Sônia Souza" is 47% and did not. Nobody chose that
     * property, and it is why a first name typed without its accent was the
     * shape that failed in practice.
     *
     * Each pair below is labelled by whether it *needed* the change or is a
     * regression guard on what already worked: the "…, already ≥ 72%" ones stay
     * green with the folding removed, the rest go red. Both are worth keeping —
     * what changed is that all of them now resolve at a deterministic rung
     * instead of a scoring one.
     *
     * @param  string  $stored  the name as it is written in the record
     * @param  string  $typed  what somebody sends over WhatsApp
     */
    #[DataProvider('accentPairs')]
    public function test_it_resolves_a_name_however_the_accents_were_typed(string $stored, string $typed): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, $stored);

        $found = app(ResolveCustomer::class)->handle($seller, $typed);

        $this->assertCount(1, $found);
        $this->assertTrue($found->first()->is($customer));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function accentPairs(): array
    {
        return [
            'first name, accent dropped' => ['Sônia Souza', 'Sonia'],
            'first name, accent typed over a record without one' => ['Sonia Souza', 'Sônia'],
            'first name with a tilde' => ['João Ribeiro', 'Joao'],
            'first name with a cedilla' => ['Conceição Dias', 'Conceicao'],
            'a company, two accents' => ['Açaí Distribuidora', 'Acai'],
            'whole name, already ≥ 72%' => ['Antônio Gonçalves', 'Antonio Goncalves'],
            'whole name with a tilde, already ≥ 72%' => ['João Ribeiro', 'Joao Ribeiro'],
        ];
    }

    /**
     * The number is typed the way somebody dials it, and that is the whole
     * difficulty: `5520981234567` is what the column holds, and not one of the
     * spellings below is that string. A rung built on `PhoneNumber::variants()`
     * alone resolves none of these while passing a test written with the stored
     * spelling — so every case here deliberately omits the country code, except
     * the one that exists to prove the stored form still works.
     *
     * @param  string  $typed  what the salesperson sends over WhatsApp
     */
    #[DataProvider('phoneSpellings')]
    public function test_it_resolves_a_customer_by_the_number_however_it_was_typed(string $typed): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Maria Souza', ['whatsapp_number' => '5520981234567']);

        $found = app(ResolveCustomer::class)->handle($seller, $typed);

        $this->assertCount(1, $found);
        $this->assertTrue($found->first()->is($customer));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function phoneSpellings(): array
    {
        return [
            'as dialled, ninth digit' => ['20981234567'],
            'as dialled, without the ninth digit' => ['2081234567'],
            'punctuated the way a keyboard offers' => ['(20) 98123-4567'],
            'spaced' => ['20 98123 4567'],
            'as it is stored' => ['5520981234567'],
            'stored spelling without the ninth digit' => ['552081234567'],
        ];
    }

    /**
     * The record WhatsApp opened with nothing to name it, reached by the digits
     * on the screen — and the decoy is the whole point of the test.
     *
     * Without the phone rung this still resolved, by accident: a placeholder
     * name *is* the number, so the fuzzy rung scores it against itself and gets
     * there anyway. An accident is not a guarantee. Put a record whose **name**
     * reads closer to what was typed beside the one whose **number** actually
     * matches, and the name ladder prefers the wrong one — confidently, and
     * with a briefing attached. An identifier has to beat a resemblance, which
     * is why the rung is first rather than last.
     */
    public function test_the_number_beats_a_record_whose_name_merely_looks_like_it(): void
    {
        $seller = $this->pairedSeller();

        $decoy = $this->customer($seller, '+20981234567', ['whatsapp_number' => '5520955554444']);
        $customer = $this->customer($seller, '+552081234567', ['whatsapp_number' => '552081234567']);

        $found = app(ResolveCustomer::class)->handle($seller, '20981234567');

        $this->assertCount(1, $found);
        $this->assertTrue($found->first()->is($customer));
        $this->assertFalse($found->first()->is($decoy));
    }

    /**
     * `phone` is free text by design, so it holds whatever was typed into the
     * form — the column is folded to digits at the comparison, not at the write.
     */
    public function test_it_resolves_a_customer_by_a_hand_typed_phone(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Maria Souza', ['phone' => '(20) 98123-4567']);

        $found = app(ResolveCustomer::class)->handle($seller, '20981234567');

        $this->assertCount(1, $found);
        $this->assertTrue($found->first()->is($customer));
    }

    /**
     * A regression guard on the ladder, not on the digit gate: a name with a
     * number in it reaches the name rungs whether the gate is there or not,
     * because the phone rung finds nothing and falls through. What would break
     * this is a phone rung that *returns* something for "Loja 2 Irmãos".
     */
    public function test_a_name_carrying_a_number_still_resolves_by_name(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Loja 2 Irmãos');

        $found = app(ResolveCustomer::class)->handle($seller, 'Loja 2 Irmãos');

        $this->assertCount(1, $found);
        $this->assertTrue($found->first()->is($customer));
    }

    /**
     * A number nobody has is a "não achei", never the nearest name by
     * similarity — the last rung scores against `name`, and a string of digits
     * resembling somebody's name is not a reason to open their briefing.
     */
    public function test_an_unknown_number_resolves_to_nobody(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'Maria Souza', ['whatsapp_number' => '5520981234567']);

        $this->assertCount(0, app(ResolveCustomer::class)->handle($seller, '20955554444'));
    }

    /**
     * The rung searches inside the tenant like every other one — asserted
     * separately, because it is a new query and the global scope is what
     * carries it.
     */
    public function test_it_never_reaches_another_organizations_customer_by_number(): void
    {
        $seller = $this->pairedSeller();

        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->customer($stranger, 'Maria Souza', ['whatsapp_number' => '5520981234567']);

        Tenancy::useId($seller->organization_id);

        $this->assertCount(0, app(ResolveCustomer::class)->handle($seller, '20981234567'));
    }

    /**
     * A shared pipeline means a colleague's customer is reachable — but never
     * the one chosen for somebody who has their own by that name.
     */
    public function test_it_prefers_the_salespersons_own_customer(): void
    {
        $seller = $this->pairedSeller();
        $colleague = User::factory()->create(['organization_id' => $seller->organization_id]);

        $theirs = $this->customer($colleague, 'João Silva');
        $mine = $this->customer($seller, 'João Silva');

        $found = app(ResolveCustomer::class)->handle($seller, 'João Silva');

        $this->assertCount(1, $found);
        $this->assertTrue($found->first()->is($mine));
        $this->assertFalse($found->first()->is($theirs));
    }

    /**
     * The resolver searches inside the tenant, so this should never fire —
     * which is exactly why it is asserted.
     */
    public function test_it_never_reaches_another_organizations_customer(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->customer($stranger, 'João Silva');

        Tenancy::useId($seller->organization_id);

        $found = app(ResolveCustomer::class)->handle($seller, 'João Silva');

        $this->assertCount(1, $found);
        $this->assertSame($seller->organization_id, $found->first()->organization_id);
    }

    // ------------------------------------------------------------------ replies

    /**
     * WhatsApp refuses a body over 4096 characters, and a briefing goes past
     * that without trying.
     */
    public function test_a_long_reply_is_cut_to_fit_with_the_link_intact(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $body = Reply::fit(str_repeat('a', 6000), $customer);

        $this->assertLessThanOrEqual(Reply::MAX_LENGTH, mb_strlen($body));
        $this->assertStringEndsWith(route('customers.show', $customer), $body);
    }

    public function test_the_job_leaves_no_tenant_behind(): void
    {
        $seller = $this->pairedSeller();

        TunedAgent::fake([json_encode(['intent' => 'agenda', 'customer_name' => null])]);

        $inbound = $this->inbound($seller, 'minha agenda');

        Tenancy::forget();

        $this->runJob($seller, $inbound);

        $this->assertNull(Tenancy::current());
    }

    /**
     * "minha agenda" answers with both kinds, and says which is which.
     *
     * The distinction survives the trip to the phone or it may as well not
     * exist: "até quinta" about a meeting reads as something you could do
     * early, and a salesperson planning their week off that would show up on
     * the wrong day.
     */
    public function test_the_agenda_reply_tells_a_task_from_an_event(): void
    {
        // Pinned to a Tuesday. Both of these put their entry on `now()->addDay()`
        // and then read it back out of "Sua semana" — so run on a Sunday,
        // tomorrow is next week, the reply is empty and the test fails one day
        // in seven. The clock is the fixture here, not the environment.
        $this->travelTo(Carbon::parse('2026-09-08 09:00:00'));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Silva');

        Tenancy::useId($seller->organization_id);

        $customer->agendaEntries()->create([
            'kind' => AgendaEntryKind::Task,
            'title' => 'Enviar a proposta',
            'due_date' => now()->addDay()->toDateString(),
        ]);
        $customer->agendaEntries()->create([
            'kind' => AgendaEntryKind::Event,
            'title' => 'Reunião de fechamento',
            'due_date' => now()->addDay()->toDateString(),
            'start_time' => '15:00',
        ]);

        $reply = $this->ask($seller, 'minha agenda', 'agenda', null);

        $this->assertStringContainsString('até '.now()->addDay()->format('d/m'), $reply);
        $this->assertStringContainsString('às 15:00', $reply);
        $this->assertStringNotContainsString('até '.now()->addDay()->format('d/m').' às 15:00', $reply);
    }

    /**
     * An event is never `done`, so "tudo concluído" must not be the answer to a
     * week that still has a meeting in it.
     */
    public function test_an_event_keeps_the_week_open_even_when_every_task_is_done(): void
    {
        // Pinned to a Tuesday. Both of these put their entry on `now()->addDay()`
        // and then read it back out of "Sua semana" — so run on a Sunday,
        // tomorrow is next week, the reply is empty and the test fails one day
        // in seven. The clock is the fixture here, not the environment.
        $this->travelTo(Carbon::parse('2026-09-08 09:00:00'));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Silva');

        Tenancy::useId($seller->organization_id);

        $customer->agendaEntries()->create([
            'kind' => AgendaEntryKind::Task,
            'title' => 'Enviar a proposta',
            'due_date' => now()->addDay()->toDateString(),
            'done' => true,
        ]);
        $customer->agendaEntries()->create([
            'kind' => AgendaEntryKind::Event,
            'title' => 'Reunião de fechamento',
            'due_date' => now()->addDay()->toDateString(),
        ]);

        $reply = $this->ask($seller, 'minha agenda', 'agenda', null);

        $this->assertStringContainsString('Reunião de fechamento', $reply);
        $this->assertStringNotContainsString('já está concluído', $reply);
    }

    public function test_a_failed_job_marks_the_message_failed(): void
    {
        $seller = $this->pairedSeller();
        $inbound = $this->inbound($seller, 'minha agenda');

        Tenancy::forget();

        (new HandleAssistantCommand($seller->organization_id, $inbound->id))
            ->failed(new \RuntimeException('a IA caiu'));

        Tenancy::useId($seller->organization_id);

        $this->assertSame('failed', AssistantMessage::find($inbound->id)->status);
    }

    /**
     * The outbound row is written *after* the message is delivered, so an
     * exception there would fail the job, retry it, and send the salesperson
     * the same answer twice. Bookkeeping must not be able to duplicate a send.
     */
    public function test_a_repeated_message_id_does_not_duplicate_the_send(): void
    {
        $this->replyMessageId = 'wamid.SEMPRE-O-MESMO';

        $seller = $this->pairedSeller();

        $this->ask($seller, 'minha agenda', 'agenda', null);
        $this->ask($seller, 'quem está parado?', 'parados', null);

        Tenancy::useId($seller->organization_id);

        // Two questions, two sends, and no crash — the second reply simply
        // overwrote the row rather than colliding on the unique index.
        Http::assertSentCount(2);
        $this->assertSame(1, AssistantMessage::where('direction', 'out')->count());
        $this->assertSame(2, AssistantMessage::where('direction', 'in')->where('status', 'done')->count());
    }

    public function test_it_stores_both_sides_of_the_thread(): void
    {
        $seller = $this->pairedSeller();

        $this->ask($seller, 'minha agenda', 'agenda', null);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(1, AssistantMessage::where('direction', 'in')->count());
        $this->assertSame(1, AssistantMessage::where('direction', 'out')->count());
        $this->assertSame('done', AssistantMessage::where('direction', 'in')->first()->status);
    }

    // ---------------------------------------------------------------- helpers

    private function interaction(Customer $customer, \DateTimeInterface $at): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Oi',
            'occurred_at' => $at,
        ]);
    }
}
