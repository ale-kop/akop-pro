<?php

namespace Tests\Feature;

use App\Enums\AgendaEntryKind;
use App\Enums\CustomerKind;
use App\Enums\DealStatus;
use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use App\Enums\InteractionType;
use App\Enums\RecommendationVerdict;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\FollowUpAnswer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Customers\RecommendationService;
use App\Support\Customers\Recommendation;
use Tests\Concerns\AssertsWhatsAppLinks;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Para decidir hoje", on the home — the questions asked about customers that
 * went cold, and what answering them does.
 *
 * Driven through the page and the endpoints, as the rest of the suite drives
 * screens: what matters is which card a salesperson sees and what a press of a
 * button leaves behind in the record.
 */
class FollowUpQueueTest extends TestCase
{
    use AssertsWhatsAppLinks;
    use RefreshesTenantDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-05 10:00:00');

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->actingAs($this->seller);
    }

    public function test_an_overdue_task_is_asked_about(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $this->entry($customer, 'Enviar orçamento de 3 unidades', '2026-11-03');

        $this->home()
            ->assertSee('Para decidir hoje')
            ->assertSee('Tarefa vencida')
            ->assertSee('Posso remarcar “Enviar orçamento de 3 unidades” para hoje?')
            ->assertSee('Sim, remarcar para hoje');
    }

    public function test_a_broken_promise_is_asked_about(): void
    {
        $customer = $this->customer('Fernanda Costa', whatsapp: '5520988887777');
        $this->entry($customer, 'Mandar as medidas da loja', '2026-11-02', AgendaEntryKind::Promise);

        $response = $this->home()
            ->assertSee('Promessa vencida')
            ->assertSee('Posso abrir a conversa para lembrar Fernanda?')
            ->assertSee('Já cumpriu');

        $this->assertWhatsAppLinksOpenElsewhere($response->getContent());
    }

    public function test_a_deal_past_its_stage_is_asked_about(): void
    {
        $customer = $this->customer('Juliana Prado');
        $this->deal($customer, 'Reforma do escritório', stageDaysAgo: 20); // Interesse allows 14

        $this->home()
            ->assertSee('Esfriou · Interesse')
            ->assertSee('20 dias na etapa, quando o prazo é 14.')
            ->assertSee('A negociação “Reforma do escritório” ainda está de pé?')
            ->assertSee('Não fechou — encerrar');
    }

    public function test_a_negotiation_nobody_has_spoken_about_in_a_week_is_asked_about(): void
    {
        $customer = $this->customer('Marcos Silva');
        $this->deal($customer, 'Plano anual', stageDaysAgo: 10, openedDaysAgo: 10);
        $this->message($customer, 'in', '2026-10-27 09:00:00');

        $this->home()
            ->assertSee('Sem conversa · Interesse')
            ->assertSee('9 dias sem conversa')
            ->assertSee('A última mensagem da conversa foi do cliente')
            ->assertSee('Posso abrir a conversa com Marcos?');
    }

    public function test_a_deal_in_time_and_in_conversation_is_left_alone(): void
    {
        $customer = $this->customer('Bianca Rocha');
        $this->deal($customer, 'Contrato anual', stageDaysAgo: 3, openedDaysAgo: 3);
        $this->entry($customer, 'Enviar contrato', '2026-11-06');

        $this->home()
            ->assertSee('Nada esperando por você agora')
            ->assertDontSee('data-queue-card', false);
    }

    /**
     * Three cold things about one person are one conversation with that
     * person, and what the seller owes is asked first.
     */
    public function test_one_card_per_customer_asking_the_most_urgent_thing(): void
    {
        $customer = $this->customer('Marcos Silva');
        $this->deal($customer, 'Plano anual', stageDaysAgo: 20, openedDaysAgo: 30);
        $this->entry($customer, 'Responder sobre a proposta', '2026-11-01', AgendaEntryKind::Promise);
        $this->entry($customer, 'Ligar para o Marcos', '2026-11-04');

        $content = $this->home()
            ->assertSee('Posso remarcar “Ligar para o Marcos” para hoje?')
            ->assertSee('Promessa “Responder sobre a proposta” venceu há 4 dias (01/11)')
            ->assertSee('20 dias em Interesse (prazo da etapa: 14)')
            ->getContent();

        $this->assertSame(1, substr_count($content, 'data-queue-card'));
    }

    public function test_only_the_sellers_own_customers_are_asked_about(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $theirs = $this->customer('Cliente do Colega', owner: $colleague);
        $this->entry($theirs, 'Tarefa do colega', '2026-11-01');

        $this->home()->assertDontSee('Tarefa do colega');
    }

    public function test_a_colleague_thread_is_never_asked_about(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $thread = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id,
            'kind' => CustomerKind::Colleague,
            'assigned_to' => $this->seller->id,
            'colleague_user_id' => $colleague->id,
            'name' => $colleague->name,
        ]);
        $this->entry($thread, 'Revisar a escala', '2026-11-01');

        // Its tasks still reach the week's agenda, which is its owner's; it is
        // the question that a thread never gets.
        $this->home()->assertDontSee('Posso remarcar “Revisar a escala” para hoje?');
    }

    public function test_a_customer_whose_reading_says_wait_is_named_under_the_queue_instead(): void
    {
        $customer = $this->customer('Thiago Nunes');
        $this->deal($customer, 'Academia', stageDaysAgo: 20);

        $this->readings(fn () => new Recommendation(
            RecommendationVerdict::Wait,
            because: 'A sócia está de férias.',
            until: 'até 12/nov, quando a sócia volta',
        ));

        $this->home()
            ->assertSee('Também olhei, e não é hora:')
            ->assertSee('Thiago Nunes')
            ->assertSee('até 12/nov, quando a sócia volta')
            ->assertDontSee('data-queue-card', false);
    }

    public function test_a_reading_that_says_act_fills_in_the_message_and_the_link(): void
    {
        $customer = $this->customer('Marcos Silva', whatsapp: '5520999990000');
        $this->deal($customer, 'Plano anual', stageDaysAgo: 20);

        $this->readings(fn () => new Recommendation(
            RecommendationVerdict::Act,
            because: 'A diretoria já se reuniu.',
            channel: InteractionType::WhatsApp,
            opening: 'Oi Marcos, conseguiu levar a proposta para a diretoria?',
        ));

        $response = $this->home()
            ->assertSee('A diretoria já se reuniu.')
            ->assertSee('Oi Marcos, conseguiu levar a proposta para a diretoria?')
            ->assertSee('https://wa.me/5520999990000?text='.rawurlencode('Oi Marcos, conseguiu levar a proposta para a diretoria?'), false);

        $this->assertWhatsAppLinksOpenElsewhere($response->getContent());
    }

    /**
     * The home never spends a model call by being opened: without a reading
     * there is a button, and the button is the consent.
     */
    public function test_without_a_reading_the_card_offers_to_write_the_message(): void
    {
        $customer = $this->customer('Marcos Silva', whatsapp: '5520999990000');
        $this->deal($customer, 'Plano anual', stageDaysAgo: 20);

        $this->readings(fn () => null, forbidCompute: true);

        $this->home()
            ->assertSee('Escrever a mensagem')
            ->assertSee(route('follow-up.message', $customer), false);
    }

    public function test_writing_the_message_asks_for_the_reading_once(): void
    {
        $customer = $this->customer('Marcos Silva', whatsapp: '5520999990000');
        $this->deal($customer, 'Plano anual', stageDaysAgo: 20);

        $answer = new Recommendation(
            RecommendationVerdict::Act,
            channel: InteractionType::WhatsApp,
            opening: 'Oi Marcos, tudo certo por aí?',
        );

        $asked = false;
        $mock = $this->mock(RecommendationService::class);
        $mock->shouldReceive('cached')->andReturnUsing(function () use (&$asked, $answer) {
            return $asked ? $answer : null;
        });
        $mock->shouldReceive('claim')->once()->andReturn(true);
        // The claim is given back once the reading is done.
        $mock->shouldReceive('release')->once();
        $mock->shouldReceive('for')->once()->andReturnUsing(function () use (&$asked, $answer) {
            $asked = true;

            return $answer;
        });

        $response = $this->postJson(route('follow-up.message', $customer))
            ->assertOk()
            ->assertJsonPath('updatableSlots.0.id', 'follow-up-queue-slot');

        $this->assertStringContainsString('Oi Marcos, tudo certo por aí?', $this->slot($response));
    }

    /**
     * A message's words are its line owner's: a customer's message on a
     * colleague's line is never quoted on this seller's home.
     */
    public function test_the_customers_words_are_quoted_only_when_the_seller_may_read_them(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $customer = $this->customer('Marcos Silva');
        $this->deal($customer, 'Plano anual', stageDaysAgo: 20);
        $this->message($customer, 'in', '2026-11-04 09:00:00', 'Te respondo até sexta', $colleague);

        $this->home()
            ->assertDontSee('Te respondo até sexta')
            ->assertDontSee('O que o cliente disse');

        $this->message($customer, 'in', '2026-11-04 10:00:00', 'Levo pra diretoria na quinta');

        $this->home()
            ->assertSee('O que o cliente disse')
            ->assertSee('Levo pra diretoria na quinta');
    }

    public function test_finishing_a_task_ticks_it_and_records_the_answer(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Enviar orçamento', '2026-11-03');

        $slot = $this->slot($this->answer($customer, FollowUpAction::Complete, FollowUpSignal::OverdueTask, $entry->id));

        $this->assertStringContainsString('Ricardo:', $slot);
        $this->assertStringContainsString('Tarefa concluída', $slot);
        $this->assertStringContainsString('Desfazer', $slot);
        $this->assertStringNotContainsString('data-queue-card', $slot);

        $this->assertTrue($entry->fresh()->done);
        $this->assertDatabaseHas('follow_up_answers', [
            'customer_id' => $customer->id,
            'user_id' => $this->seller->id,
            'signal' => 'overdue_task',
            'subject_id' => $entry->id,
            'action' => 'complete',
        ]);
    }

    public function test_rescheduling_a_task_moves_it_and_undo_moves_it_back(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Enviar orçamento', '2026-11-03');

        $this->answer($customer, FollowUpAction::RescheduleToday, FollowUpSignal::OverdueTask, $entry->id)->assertOk();

        $this->assertSame('2026-11-05', $entry->fresh()->due_date->toDateString());

        $this->assertStringContainsString(
            'Posso remarcar “Enviar orçamento” para hoje?',
            $this->slot($this->deleteJson(route('follow-up.destroy', FollowUpAnswer::sole()))),
        );

        $this->assertSame('2026-11-03', $entry->fresh()->due_date->toDateString());
        $this->assertNotNull(FollowUpAnswer::sole()->undone_at);
    }

    public function test_closing_a_deal_as_lost_and_taking_it_back_restores_its_step_and_its_clock(): void
    {
        $customer = $this->customer('Juliana Prado');
        $deal = $this->deal($customer, 'Reforma do escritório', stageDaysAgo: 20);
        $stage = $deal->stage_id;
        $entered = $deal->stage_entered_at->toDateTimeString();

        $this->assertStringContainsString(
            'Negócio movido para não concretizado',
            $this->slot($this->answer($customer, FollowUpAction::MarkLost, FollowUpSignal::StaleDeal, $deal->id)),
        );

        $this->assertSame(DealStatus::Lost, $deal->fresh()->status);

        $this->travel(5)->seconds();
        $this->deleteJson(route('follow-up.destroy', FollowUpAnswer::sole()))->assertOk();

        $deal->refresh();
        $this->assertSame(DealStatus::Open, $deal->status);
        $this->assertSame($stage, $deal->stage_id);
        $this->assertSame($entered, $deal->stage_entered_at->toDateTimeString());
        $this->assertNull($deal->closed_at);
    }

    /**
     * A change somebody made after the answer belongs to that later decision.
     */
    public function test_undo_leaves_alone_a_task_that_was_changed_since(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Enviar orçamento', '2026-11-03');

        $this->answer($customer, FollowUpAction::RescheduleToday, FollowUpSignal::OverdueTask, $entry->id)->assertOk();

        $this->travel(1)->minutes();
        $entry->fresh()->update(['due_date' => '2026-11-20']);

        $this->deleteJson(route('follow-up.destroy', FollowUpAnswer::sole()))->assertOk();

        $this->assertSame('2026-11-20', $entry->fresh()->due_date->toDateString());
    }

    /**
     * Nothing on record changes when the chat is opened, so the answer itself
     * is what keeps the question from coming straight back.
     */
    public function test_opening_the_chat_quiets_the_customer_for_three_days(): void
    {
        $customer = $this->customer('Marcos Silva', whatsapp: '5520999990000');
        $deal = $this->deal($customer, 'Plano anual', stageDaysAgo: 20);

        $slot = $this->slot($this->answer($customer, FollowUpAction::OpenWhatsapp, FollowUpSignal::StaleDeal, $deal->id));

        $this->assertStringContainsString('Conversa aberta no seu WhatsApp', $slot);
        $this->assertStringNotContainsString('data-queue-card', $slot);

        $this->travelTo('2026-11-07 10:00:00');
        $this->home()->assertDontSee('A negociação “Plano anual” ainda está de pé?');

        $this->travelTo('2026-11-08 10:01:00');
        $this->home()->assertSee('A negociação “Plano anual” ainda está de pé?');
    }

    public function test_undoing_a_reminder_brings_the_question_back_at_once(): void
    {
        $customer = $this->customer('Marcos Silva');
        $deal = $this->deal($customer, 'Plano anual', stageDaysAgo: 20);

        $this->answer($customer, FollowUpAction::RemindInAWeek, FollowUpSignal::StaleDeal, $deal->id)->assertOk();
        $this->home()->assertDontSee('A negociação “Plano anual” ainda está de pé?');

        $this->deleteJson(route('follow-up.destroy', FollowUpAnswer::sole()))->assertOk();
        $this->home()->assertSee('A negociação “Plano anual” ainda está de pé?');
    }

    public function test_the_answered_card_gives_way_to_the_one_after_it(): void
    {
        $first = $this->customer('Ana Lima');
        $second = $this->customer('Bruno Melo');
        $third = $this->customer('Carla Dias');
        $a = $this->entry($first, 'Tarefa da Ana', '2026-11-01');
        $this->entry($second, 'Tarefa do Bruno', '2026-11-02');
        $this->entry($third, 'Tarefa da Carla', '2026-11-03');

        $content = $this->answer($first, FollowUpAction::Complete, FollowUpSignal::OverdueTask, $a->id, next: $third->id)
            ->assertOk()
            ->json('updatableSlots.0.content');

        $this->assertMatchesRegularExpression('/id="follow-up-'.$third->id.'"\s+data-queue-card\s+data-index="\d"\s+data-state="current"/', $content);
    }

    public function test_an_answer_the_question_does_not_offer_is_refused(): void
    {
        $customer = $this->customer('Fernanda Costa');
        $entry = $this->entry($customer, 'Mandar as medidas', '2026-11-02', AgendaEntryKind::Promise);

        $this->answer($customer, FollowUpAction::MarkLost, FollowUpSignal::OverduePromise, $entry->id)
            ->assertUnprocessable();

        $this->assertDatabaseCount('follow_up_answers', 0);
    }

    public function test_a_subject_of_another_customer_is_not_answered(): void
    {
        $customer = $this->customer('Fernanda Costa');
        $other = $this->customer('Outra Pessoa');
        $entry = $this->entry($other, 'Tarefa de outra pessoa', '2026-11-02');

        $this->answer($customer, FollowUpAction::Complete, FollowUpSignal::OverdueTask, $entry->id)
            ->assertOk()
            ->assertJsonPath('message', 'Isso já mudou — atualizei a lista.');

        $this->assertFalse($entry->fresh()->done);
        $this->assertSame(0, FollowUpAnswer::count());
    }

    public function test_a_deal_of_another_seller_is_not_answered(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $customer = $this->customer('Fernanda Costa');
        $deal = $this->deal($customer, 'Negócio do colega', stageDaysAgo: 20, owner: $colleague);

        $this->answer($customer, FollowUpAction::MarkLost, FollowUpSignal::StaleDeal, $deal->id)
            ->assertJsonPath('message', 'Isso já mudou — atualizei a lista.');

        $this->assertSame(DealStatus::Open, $deal->fresh()->status);
    }

    /**
     * Between the page being drawn and the button being pressed, somebody
     * else completed the task: "Já fiz" is refused rather than written, or its
     * undo would un-tick their work.
     */
    public function test_an_answer_to_a_question_that_no_longer_holds_is_refused(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Enviar orçamento', '2026-11-03');
        $entry->update(['done' => true]);

        $this->answer($customer, FollowUpAction::Complete, FollowUpSignal::OverdueTask, $entry->id)
            ->assertJsonPath('message', 'Isso já mudou — atualizei a lista.')
            ->assertJsonPath('type', 'warning');

        $this->assertSame(0, FollowUpAnswer::count());
    }

    /**
     * "Não fechou" on a deal a colleague moved on since: the deal is no longer
     * past its stage, so the question is not asked and the deal stays open.
     */
    public function test_closing_a_deal_that_moved_on_since_is_refused(): void
    {
        $customer = $this->customer('Juliana Prado');
        $deal = $this->deal($customer, 'Reforma do escritório', stageDaysAgo: 20);
        $deal->forceFill(['stage_entered_at' => now()->subDay()])->save();

        $this->answer($customer, FollowUpAction::MarkLost, FollowUpSignal::StaleDeal, $deal->id)
            ->assertJsonPath('message', 'Isso já mudou — atualizei a lista.');

        $this->assertSame(DealStatus::Open, $deal->fresh()->status);
    }

    /**
     * The question is the customer's own seller's. An administrator looking
     * at a colleague's customer has no card for them.
     */
    public function test_only_the_customers_own_seller_may_answer(): void
    {
        $colleague = User::factory()->admin()->create(['organization_id' => $this->seller->organization_id]);
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Enviar orçamento', '2026-11-03');

        $this->actingAs($colleague);

        $this->answer($customer, FollowUpAction::Complete, FollowUpSignal::OverdueTask, $entry->id)->assertForbidden();

        $this->assertFalse($entry->fresh()->done);
    }

    /**
     * The scan writes tasks nobody ticks off. A month past its day, a task is
     * not what the morning should open with — and among the rest, what went
     * cold most recently comes first.
     */
    public function test_long_forgotten_tasks_are_not_asked_and_the_freshest_comes_first(): void
    {
        $old = $this->customer('Antiga Silva');
        $this->entry($old, 'Tarefa de setembro', '2026-09-20');

        $older = $this->customer('Bruno Lima');
        $this->entry($older, 'Tarefa de outubro', '2026-10-20');

        $recent = $this->customer('Carla Dias');
        $this->entry($recent, 'Tarefa de ontem', '2026-11-04');

        // Still on the week's agenda, which carries unfinished tasks forward;
        // it is the question that stops.
        $content = $this->home()->assertDontSee('Posso remarcar “Tarefa de setembro” para hoje?')->getContent();

        $this->assertLessThan(
            strpos($content, 'Posso remarcar “Tarefa de outubro” para hoje?'),
            strpos($content, 'Posso remarcar “Tarefa de ontem” para hoje?'),
        );
    }

    /**
     * "Lembrar em 7 dias" about a slow deal quiets that deal, not the
     * customer: a task falling due afterwards is a new question.
     */
    public function test_an_answer_quiets_what_it_answered_and_not_what_goes_cold_later(): void
    {
        $customer = $this->customer('Juliana Prado');
        $deal = $this->deal($customer, 'Reforma do escritório', stageDaysAgo: 20);
        $this->entry($customer, 'Enviar planta', '2026-11-06');

        $this->answer($customer, FollowUpAction::RemindInAWeek, FollowUpSignal::StaleDeal, $deal->id)->assertOk();

        // Every reason that was on the card — the deal is also a week without
        // a word — and not the task, which was not cold yet.
        $this->assertSame(['stale_deal:'.$deal->id, 'silent_deal:'.$deal->id], FollowUpAnswer::sole()->reasons);

        $this->travelTo('2026-11-07 10:00:00');

        $this->home()
            ->assertSee('Posso remarcar “Enviar planta” para hoje?')
            ->assertDontSee('A negociação “Reforma do escritório” ainda está de pé?');
    }

    /**
     * An answer quiets the question for whoever gave it. A customer handed to
     * a colleague is asked about on the colleague's home.
     */
    public function test_an_answer_quiets_only_the_seller_who_gave_it(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Ligar para o Ricardo', '2026-11-03');

        $this->answer($customer, FollowUpAction::RescheduleTomorrow, FollowUpSignal::OverdueTask, $entry->id)->assertOk();
        $entry->update(['due_date' => '2026-11-04']);
        FollowUpAnswer::sole()->update(['quiet_until' => now()->addDays(3)]);

        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $customer->update(['assigned_to' => $colleague->id]);

        $this->home()->assertDontSee('Ligar para o Ricardo');

        $this->actingAs($colleague);
        $this->get(route('profile.show', $colleague))->assertSee('Posso remarcar “Ligar para o Ricardo” para hoje?');
    }

    /**
     * "Esperar" bought with "Escrever a mensagem" is kept as an answer, so the
     * customer stays quiet after the half-hour cache lets go — and the next
     * load does not offer to pay for the same answer again.
     */
    public function test_a_reading_that_says_wait_is_kept_as_an_answer(): void
    {
        $customer = $this->customer('Thiago Nunes');
        $deal = $this->deal($customer, 'Academia', stageDaysAgo: 20);

        $asked = false;
        $wait = new Recommendation(RecommendationVerdict::Wait, because: 'A sócia está de férias.', until: 'até sexta');
        $mock = $this->mock(RecommendationService::class);
        $mock->shouldReceive('cached')->andReturnUsing(function () use (&$asked, $wait) {
            return $asked ? $wait : null;
        });
        $mock->shouldReceive('claim')->once()->andReturn(true);
        // The claim is given back once the reading is done.
        $mock->shouldReceive('release')->once();
        $mock->shouldReceive('for')->once()->andReturnUsing(function () use (&$asked, $wait) {
            $asked = true;

            return $wait;
        });

        $this->postJson(route('follow-up.message', $customer))->assertOk();

        $answer = FollowUpAnswer::sole();
        $this->assertSame(FollowUpAction::Wait, $answer->action);
        $this->assertSame($this->seller->id, $answer->user_id);
        $this->assertSame($deal->id, $answer->subject_id);
        // "até sexta", said on Thursday 05/11: Friday.
        $this->assertSame('2026-11-06', $answer->quiet_until->toDateString());

        // The cache lets go; the answer still holds, and nothing is offered.
        $asked = false;

        $this->home()
            ->assertSee('Também olhei, e não é hora:')
            ->assertSee('pergunto de novo em 06/11')
            ->assertDontSee('data-queue-card', false);

        $this->travelTo('2026-11-06 09:00:00');
        $this->home()->assertSee('data-queue-card', false);
    }

    /**
     * The customer screen's "Avaliar" pays for the same reading, and its
     * "esperar" answers the home's question too — once, however often it is
     * pressed.
     */
    public function test_avaliar_on_the_customer_screen_records_the_wait_once(): void
    {
        $customer = $this->customer('Thiago Nunes');
        $this->deal($customer, 'Academia', stageDaysAgo: 20);

        $mock = $this->mock(RecommendationService::class);
        $mock->shouldReceive('for')->andReturn(new Recommendation(RecommendationVerdict::TheirMove, because: 'Ficou de mandar as medidas.'));
        $mock->shouldReceive('cached')->andReturn(null);

        $this->postJson(route('customers.recommendation.store', $customer))->assertOk();
        $this->postJson(route('customers.recommendation.store', $customer))->assertOk();

        $answer = FollowUpAnswer::sole();
        $this->assertSame(FollowUpAction::Wait, $answer->action);
        $this->assertSame('2026-11-08', $answer->quiet_until->toDateString());
    }

    /**
     * A reading that says "agir" writes no answer, and neither does a wait
     * about a customer with nothing cold — there is no question to answer.
     */
    public function test_only_a_wait_about_a_question_is_recorded(): void
    {
        $customer = $this->customer('Thiago Nunes');

        $mock = $this->mock(RecommendationService::class);
        $mock->shouldReceive('for')->andReturn(new Recommendation(RecommendationVerdict::Wait, because: 'Nada a fazer.'));
        $mock->shouldReceive('cached')->andReturn(null);

        $this->postJson(route('customers.recommendation.store', $customer))->assertOk();

        $this->assertSame(0, FollowUpAnswer::count());
    }

    /**
     * "Desfazer" over something that changed after the answer leaves it as it
     * is — and says so, rather than looking like it worked.
     */
    public function test_undo_says_when_it_could_not_put_something_back(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Enviar orçamento', '2026-11-03');
        $this->answer($customer, FollowUpAction::RescheduleToday, FollowUpSignal::OverdueTask, $entry->id)->assertOk();

        $this->travel(5)->minutes();
        $entry->update(['due_date' => '2026-11-10']);

        $this->deleteJson(route('follow-up.destroy', FollowUpAnswer::sole()))
            ->assertOk()
            ->assertJsonPath('type', 'warning')
            ->assertJsonPath('message', 'Não desfiz a alteração: ela mudou depois da sua resposta. A pergunta voltou para a lista.');
    }

    public function test_only_whoever_answered_can_take_it_back(): void
    {
        $customer = $this->customer('Ricardo Alves');
        $entry = $this->entry($customer, 'Enviar orçamento', '2026-11-03');
        $this->answer($customer, FollowUpAction::Complete, FollowUpSignal::OverdueTask, $entry->id)->assertOk();

        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $this->actingAs($colleague);

        $this->deleteJson(route('follow-up.destroy', FollowUpAnswer::sole()))->assertForbidden();

        $this->assertTrue($entry->fresh()->done);
    }

    public function test_what_customers_owe_is_listed_on_the_home(): void
    {
        $customer = $this->customer('Bianca Rocha');
        $this->entry($customer, 'Enviar os documentos do CNPJ', '2026-11-06', AgendaEntryKind::Promise);

        $this->home()
            ->assertSee('Me devem')
            ->assertSeeInOrder(['Bianca', 'enviar os documentos do CNPJ', 'até']);
    }

    /**
     * The button's label is `inline-flex`: a name and the words after it as
     * siblings there are two flex items, and on a phone the name stands as a
     * column with the sentence squeezed beside it. One span is one item, which
     * wraps like a sentence.
     */
    public function test_a_promise_reads_as_one_wrapping_sentence(): void
    {
        $customer = $this->customer('Bianca Rocha');
        $this->entry($customer, 'Enviar os documentos do CNPJ', '2026-11-06', AgendaEntryKind::Promise);

        $this->assertMatchesRegularExpression(
            '~<span data-label class="inline-flex[^"]*"><span data-entry-heading><span class="font-semibold">Bianca</span> enviar os documentos do CNPJ</span></span>~',
            $this->home()->getContent(),
        );
    }

    /**
     * The queue's HTML out of a JSON answer — read as a string, because the
     * JSON escapes every accent and `assertSee` would search the escapes.
     */
    private function slot($response): string
    {
        $response->assertOk()->assertJsonPath('updatableSlots.0.id', 'follow-up-queue-slot');

        return $response->json('updatableSlots.0.content');
    }

    private function home()
    {
        return $this->get(route('profile.show', $this->seller))->assertOk();
    }

    private function answer(Customer $customer, FollowUpAction $action, FollowUpSignal $signal, int $subjectId, ?int $next = null)
    {
        return $this->postJson(route('follow-up.store', [$customer, $action]), [
            'signal' => $signal->value,
            'subject_id' => $subjectId,
            'next' => $next,
        ]);
    }

    /**
     * Stands in for the recommendation's cache. `forbidCompute` makes a model
     * call fail the test — the home must never make one.
     */
    private function readings(callable $cached, bool $forbidCompute = false): void
    {
        $mock = $this->mock(RecommendationService::class);
        $mock->shouldReceive('cached')->andReturnUsing($cached);

        if ($forbidCompute) {
            $mock->shouldNotReceive('for');
        }
    }

    private function customer(string $name, ?User $owner = null, ?string $whatsapp = null): Customer
    {
        $owner ??= $this->seller;

        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => $name,
            'whatsapp_number' => $whatsapp,
        ]);
    }

    private function entry(Customer $customer, string $title, string $due, AgendaEntryKind $kind = AgendaEntryKind::Task): AgendaEntry
    {
        return AgendaEntry::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'kind' => $kind,
            'title' => $title,
            'due_date' => $due,
            'done' => false,
        ]);
    }

    private function deal(Customer $customer, string $title, int $stageDaysAgo, ?int $openedDaysAgo = null, ?User $owner = null): Deal
    {
        $deal = Deal::start($customer, [
            'user_id' => ($owner ?? $this->seller)->id,
            'title' => $title,
            'opened_at' => now()->subDays($openedDaysAgo ?? $stageDaysAgo),
        ]);

        $deal->forceFill(['stage_entered_at' => now()->subDays($stageDaysAgo)])->save();

        return $deal->fresh();
    }

    private function message(Customer $customer, string $direction, string $at, string $content = 'mensagem', ?User $lineOwner = null): Interaction
    {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => ($lineOwner ?? $this->seller)->id,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $at,
            'metadata' => ['direction' => $direction],
        ]);
    }
}
