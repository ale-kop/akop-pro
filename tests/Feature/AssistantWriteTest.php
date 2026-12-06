<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Models\AgendaEntry;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\Support\Assistant\Shortcuts;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The half of the channel that changes something.
 *
 * The design being asserted here is a split, not a feature: a write the grammar
 * read commits at once, because nothing interpreted it; a write the *model* read
 * is stated back and does nothing until somebody says yes. Several tests below
 * fake the classifier with an answer that would be wrong, then assert the right
 * thing happened anyway — a grammar path that merely agrees with the model
 * proves nothing.
 */
class AssistantWriteTest extends TestCase
{
    use DrivesTheAssistant;
    use RefreshesTenantDatabase;

    /**
     * A Tuesday, so "sexta" is three days out and never today.
     */
    private const TODAY = '2026-09-15 09:00:00';

    /**
     * The stub every grammar test installs: an answer nothing here should ever
     * produce.
     */
    private function fakeAWrongAnswer(): void
    {
        TunedAgent::fake([json_encode(['intent' => 'agenda', 'customer_name' => null])]);
    }

    // ------------------------------------------------------ writes by grammar

    public function test_the_grammar_creates_a_task_with_its_date_and_never_asks(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $reply = $this->deliver($seller, 'tarefa do João: mandar a proposta revisada até sexta');

        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'created_by' => $seller->id,
            'title' => 'mandar a proposta revisada',
            'due_date' => '2026-09-18',
            'done' => false,
        ]);

        $this->assertStringContainsString('Tarefa criada', $reply);
        $this->assertStringContainsString('18/09 (sex)', $reply);
        // Undo is advertised at the moment it becomes useful, and nowhere else.
        $this->assertStringContainsString('desfazer', $reply);
        $this->assertStringNotContainsString('Responda *sim*', $reply);

        TunedAgent::assertNeverPrompted();
    }

    /**
     * The second kind, reached by its own word.
     *
     * The day and the hour are read by `Moment`, not by the model — and the
     * order they were written in must not matter, which is what makes an event
     * worth its own test rather than a copy of the task one.
     */
    public function test_the_grammar_creates_an_event_with_its_day_and_hour(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $reply = $this->deliver($seller, 'evento do João: reunião de fechamento sexta às 15h');

        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'kind' => 'event',
            'source' => 'assistant',
            'title' => 'reunião de fechamento',
            'due_date' => '2026-09-18',
            'start_time' => '15:00:00',
            'done' => false,
        ]);

        $this->assertStringContainsString('Evento criado', $reply);
        $this->assertStringContainsString('15:00', $reply);

        TunedAgent::assertNeverPrompted();
    }

    /**
     * An event with no day is not an event.
     *
     * A task without one is perfectly ordinary — "ligar quando sobrar um tempo"
     * is a note to self — so the rule belongs to the event alone, and the
     * salesperson lands on a worked example rather than on a dateless meeting.
     */
    public function test_an_event_with_no_day_asks_instead_of_writing_one(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $reply = $this->deliver($seller, 'evento do João: passar lá qualquer hora');

        $this->assertDatabaseCount('agenda_entries', 0);
        $this->assertStringContainsString('reunião quinta às 15h', $reply);
    }

    /**
     * "Sem prazo" is the line that tells somebody their date was not understood.
     * A task quietly dated by a guess is the failure this whole flow avoids.
     */
    public function test_a_date_it_cannot_read_becomes_no_date_and_says_so(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $reply = $this->deliver($seller, 'tarefa do João: ver com o financeiro depois do feriado');

        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'title' => 'ver com o financeiro depois do feriado',
            'due_date' => null,
        ]);

        $this->assertStringContainsString('sem prazo', $reply);
    }

    public function test_the_command_word_decides_which_kind_of_interaction_it_is(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Ana Prado');

        $reply = $this->deliver($seller, 'ligação com a Ana: vai levar pro comitê na terça');

        Tenancy::useId($seller->organization_id);
        $interaction = Interaction::where('customer_id', $customer->id)->firstOrFail();

        $this->assertSame(InteractionType::Call, $interaction->type);
        $this->assertSame('vai levar pro comitê na terça', $interaction->content);
        $this->assertSame($seller->id, $interaction->user_id);
        $this->assertTrue($interaction->loggedByHand());

        // Neither sent nor received: `ConversationInsightService` reads that
        // absence as `registro`, which is what keeps a seller's own account of
        // a call from being read as the customer's words.
        $this->assertFalse($interaction->inbound());
        $this->assertFalse($interaction->outbound());

        $this->assertStringContainsString('Ligação', $reply);
    }

    public function test_a_command_word_with_nothing_after_it_asks_rather_than_writing(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $reply = $this->deliver($seller, 'tarefa do João:');

        $this->assertStringContainsString('O que você quer anotar', $reply);
        $this->assertDatabaseCount('agenda_entries', 0);
        $this->assertSame(0, $customer->interactions()->count());
    }

    /**
     * The reason the colon exists. Without it the tail is a sentence, the name
     * guards reject it, and the message belongs to the model.
     */
    public function test_a_write_without_a_colon_is_not_a_shortcut(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $this->assertNull(app(Shortcuts::class)->parse('tarefa do João ligar sexta'));
    }

    // -------------------------------------------------- writes read by a model

    public function test_a_write_the_model_read_is_stated_back_before_anything_happens(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $reply = $this->askFreely($seller, 'lembra de mandar a proposta revisada pro joão até sexta', [
            'intent' => 'tarefa',
            'customer_name' => 'joão',
            'payload' => 'mandar a proposta revisada até sexta',
        ]);

        $this->assertStringContainsString('Criar esta tarefa?', $reply);
        $this->assertStringContainsString('João Silva', $reply);
        $this->assertStringContainsString('18/09 (sex)', $reply);
        $this->assertDatabaseCount('agenda_entries', 0);

        $confirmation = $this->deliver($seller, 'sim');

        $this->assertStringContainsString('Tarefa criada', $confirmation);
        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'title' => 'mandar a proposta revisada',
            'due_date' => '2026-09-18',
        ]);
    }

    /**
     * A date said in words, end to end: the task is offered with the date, not
     * "sem prazo", and confirming writes it.
     */
    public function test_a_dictated_date_reaches_the_task_it_was_meant_for(): void
    {
        $this->travelTo(Carbon::parse('2026-09-01 15:20:00'));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');

        $reply = $this->askFreely($seller, 'Tenho que medir o galpão do Marcos no dia dez de setembro.', [
            'intent' => 'tarefa',
            'customer_name' => 'Marcos',
            'payload' => 'medir o galpão no dia dez de setembro',
        ]);

        $this->assertStringContainsString('10/09 (qui)', $reply);
        $this->assertStringNotContainsString('sem prazo', $reply);

        $this->deliver($seller, 'sim');

        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'title' => 'medir o galpão',
            'due_date' => '2026-09-10',
        ]);
    }

    public function test_a_no_writes_nothing(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $this->askFreely($seller, 'anota que o joão pediu desconto', [
            'intent' => 'registro',
            'customer_name' => 'joão',
            'payload' => 'pediu desconto',
            'kind' => 'nota',
        ]);

        $reply = $this->deliver($seller, 'não');

        $this->assertStringContainsString('não registrei nada', $reply);
        $this->assertDatabaseCount('interactions', 0);
    }

    /**
     * Anything that is not a yes or a no is a new command, and the offer dies
     * with the reply to it — the same rule a numbered list already follows.
     */
    public function test_a_sentence_instead_of_an_answer_drops_the_draft(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $this->askFreely($seller, 'anota que o joão pediu desconto', [
            'intent' => 'registro',
            'customer_name' => 'joão',
            'payload' => 'pediu desconto',
        ]);

        $this->ask($seller, 'quem está parado?', 'parados', null);

        $this->assertDatabaseCount('interactions', 0);

        // And a "sim" arriving after that answers nothing at all.
        $this->deliver($seller, 'sim');

        $this->assertDatabaseCount('interactions', 0);
    }

    public function test_a_draft_left_too_long_is_not_written_by_a_late_yes(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $this->askFreely($seller, 'anota que o joão pediu desconto', [
            'intent' => 'registro',
            'customer_name' => 'joão',
            'payload' => 'pediu desconto',
        ]);

        $this->travel(11)->minutes();

        $this->ask($seller, 'sim', 'ajuda', null);

        $this->assertDatabaseCount('interactions', 0);
    }

    /**
     * The collision worth naming. "cancelar" is a whole-message synonym for
     * `parar`, which silences the proactive notices — but the pending-write
     * check runs first, so with a draft open it drops the draft instead.
     */
    public function test_cancelar_drops_a_pending_draft_and_otherwise_still_silences_the_notices(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $this->askFreely($seller, 'anota que o joão pediu desconto', [
            'intent' => 'registro',
            'customer_name' => 'joão',
            'payload' => 'pediu desconto',
        ]);

        $this->deliver($seller, 'cancelar');

        $this->assertDatabaseCount('interactions', 0);
        $this->assertTrue($seller->fresh()->whatsapp_notices, 'A draft was open, so "cancelar" was about the draft.');

        $this->deliver($seller, 'cancelar');

        $this->assertFalse($seller->fresh()->whatsapp_notices, 'With nothing pending, "cancelar" still means "parar".');
    }

    /**
     * The two surfaces have to file a call the same way, which is the whole
     * reason `LogInteraction` exists rather than one `create()` on each side.
     * `CustomerInteractionTest` asserts the screen's half.
     */
    public function test_a_dictated_call_is_filed_under_the_only_open_deal_too(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Ana Prado');

        Tenancy::useId($seller->organization_id);

        $deal = Deal::start($customer, [
            'user_id' => $seller->id,
            'title' => 'Renovação 2027',
            'opened_at' => now(),
        ]);

        $this->deliver($seller, 'ligação com a Ana: confirmou o orçamento');

        Tenancy::useId($seller->organization_id);

        $this->assertSame($deal->id, $customer->interactions()->first()->deal_id);
    }

    // ------------------------------------------------------------------ policy

    /**
     * The ability split. With `update` refused and `view` untouched, a read
     * still works and the write does not — which is only true while the intent
     * decides the ability.
     */
    public function test_a_write_asks_for_update_and_a_read_asks_for_view(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', ['phone' => '5520987770001']);

        Gate::before(fn (User $user, string $ability) => $ability === 'update' ? false : null);

        $this->assertStringContainsString('+55 20 98777-0001', $this->deliver($seller, 'tel do João'));

        $this->expectException(HttpException::class);

        $this->deliver($seller, 'tarefa do João: ligar sexta');
    }

    // ------------------------------------------------------------- idempotency

    /**
     * Meta redelivers anything it does not get a 200 for, and the job itself
     * retries three times. Neither may produce a second task.
     */
    public function test_the_same_message_delivered_twice_writes_once(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $inbound = $this->inbound($seller, 'tarefa do João: ligar sexta');

        Tenancy::forget();
        $this->runJob($seller, $inbound);
        // The job re-reads the row by id, so handing it the same object twice
        // is exactly what a redelivery or a retry looks like from in here.
        $this->runJob($seller, $inbound);

        Tenancy::useId($seller->organization_id);

        $this->assertDatabaseCount('agenda_entries', 1);
    }

    // -------------------------------------------------------------------- undo

    public function test_desfazer_removes_the_task_it_just_created(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $this->deliver($seller, 'tarefa do João: ligar sexta');

        Tenancy::useId($seller->organization_id);
        $this->assertDatabaseCount('agenda_entries', 1);

        $reply = $this->deliver($seller, 'desfazer');

        $this->assertStringContainsString('Tarefa apagada', $reply);

        // Gone from the agenda, still on the record — `agenda_entries` is
        // soft-deleted, so the count that matters is the model's.
        $this->assertSame(0, AgendaEntry::count());
        $this->assertSame(1, AgendaEntry::onlyTrashed()->count());
    }

    /**
     * A write is not consumed by the conversation moving on: being told the
     * task was created and answering "obrigado" must not put the undo out of
     * reach.
     */
    public function test_desfazer_still_reaches_a_write_a_couple_of_replies_back(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva');

        $this->deliver($seller, 'tarefa do João: ligar sexta');
        $this->deliver($seller, 'obrigado');

        $this->deliver($seller, 'desfazer');

        Tenancy::useId($seller->organization_id);
        $this->assertSame(0, AgendaEntry::count());
    }

    public function test_the_same_write_cannot_be_undone_twice(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $this->deliver($seller, 'tarefa do João: ligar sexta');
        $this->deliver($seller, 'desfazer');

        Tenancy::useId($seller->organization_id);
        $customer->agendaEntries()->create(['title' => 'algo que ninguém pediu pra apagar']);

        $reply = $this->deliver($seller, 'desfazer');

        $this->assertStringContainsString('Não tem nada recente', $reply);

        // One left on the agenda; the undone one is still on the record.
        $this->assertSame(1, AgendaEntry::count());
        $this->assertSame(1, AgendaEntry::onlyTrashed()->count());
    }

    /**
     * The guard that matters most. `desfazer` reaches only what this assistant
     * wrote — never a message a customer actually sent, which is a record of
     * what was said and not ours to remove.
     */
    public function test_desfazer_refuses_an_interaction_the_webhook_recorded(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $this->deliver($seller, 'nota do João: pediu desconto');

        Tenancy::useId($seller->organization_id);

        $ours = Interaction::where('customer_id', $customer->id)->firstOrFail();

        // Rewrite the row as if it had come from the webhook. The reference the
        // assistant stored still points at it, which is exactly the case the
        // guard is for.
        $ours->update(['metadata' => ['direction' => 'in']]);

        $reply = $this->deliver($seller, 'desfazer');

        $this->assertStringContainsString('já não está mais lá', $reply);
        $this->assertModelExists($ours->fresh());
    }

    public function test_desfazer_with_nothing_to_undo_says_so(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();

        $this->assertStringContainsString('Não tem nada recente', $this->deliver($seller, 'desfazer'));
    }

    // ------------------------------------------------------- the reuse payoff

    /**
     * The assertion that proves reusing `interactions` was the point rather
     * than a convenience. Staleness reads `Customer::latestInteraction()`,
     * which is type-agnostic — so a logged call is what finally clears a
     * customer a salesperson has been phoning all week.
     */
    public function test_a_logged_call_clears_the_customer_from_the_stale_list(): void
    {
        $this->fakeAWrongAnswer();

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        Tenancy::useId($seller->organization_id);

        $this->assertSame(
            [$customer->id],
            app(DashboardOverviewService::class)->needsFollowUp($seller)['customers']->pluck('id')->all(),
        );

        $this->deliver($seller, 'ligação com o João: falamos por telefone hoje');

        Tenancy::useId($seller->organization_id);

        $this->assertSame(
            0,
            app(DashboardOverviewService::class)->needsFollowUp($seller->fresh())['count'],
        );
    }

    // ----------------------------------------------------------------- helpers

    /**
     * One message put through the channel with the model answering exactly
     * this — payload and kind included, which `ask()` cannot express.
     */
    private function askFreely(User $seller, string $message, array $answer): string
    {
        TunedAgent::fake([json_encode($answer)]);

        return $this->deliver($seller, $message);
    }
}
