<?php

namespace Tests\Feature;

use App\Actions\Agenda\RecordPendingRequests;
use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\DealStatus;
use App\Enums\DealValueSource;
use App\Enums\InteractionType;
use App\Enums\UsageFeature;
use App\Jobs\DetectPendingRequests;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The sweep that turns "the customer asked and nobody answered" into a line on
 * the agenda.
 *
 * Two things are being defended here and they pull in opposite directions. It
 * has to *find* the request — the whole feature is that nothing else in the app
 * notices one. And it has to find it **once**: the sweep runs every thirty
 * minutes against the same conversation, so an implementation with no watermark
 * would hand a salesperson the same task forty-eight times a day and cost a
 * model call for each one.
 */
class PendingRequestScanTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * A Tuesday, so "sexta" has somewhere ahead of it to land and the D+3
     * fallback does not collide with it.
     */
    private const TODAY = '2026-09-15 14:30:00';

    /** How many times the conversation has been moved on. {@see conversationMovesOn()} */
    private int $moved = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY));
    }

    // ------------------------------------------------------ picking the work

    public function test_it_queues_a_conversation_that_went_quiet_with_a_question_open(): void
    {
        Bus::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->inbound($customer, 'Consegue me mandar a proposta revisada?', now()->subHours(2));

        Tenancy::forget();

        $this->artisan('assistant:scan-pending-requests')->assertSuccessful();

        Bus::assertDispatched(
            DetectPendingRequests::class,
            fn (DetectPendingRequests $job) => $job->customerId === $customer->id
                && $job->organizationId === $seller->organization_id,
        );
    }

    /**
     * A conversation still in progress is not a request without an answer — it
     * is a conversation, and a salesperson typing a reply right now does not
     * need a task telling them to.
     */
    public function test_it_leaves_a_conversation_that_is_still_moving_alone(): void
    {
        Bus::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->inbound($customer, 'Consegue me mandar a proposta?', now()->subMinutes(5));

        Tenancy::forget();

        $this->artisan('assistant:scan-pending-requests')->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    /**
     * The horizon is what stops the first run after this ships from reading
     * every conversation in the database and handing everybody a morning of
     * tasks from threads that died months ago.
     */
    public function test_it_does_not_reach_past_the_horizon(): void
    {
        Bus::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->inbound($customer, 'E aí, novidades?', now()->subDays(RecordPendingRequests::HORIZON_DAYS + 1));

        Tenancy::forget();

        $this->artisan('assistant:scan-pending-requests')->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    /**
     * An entry nobody sees is a row, not a reminder.
     */
    public function test_it_skips_a_customer_nobody_is_assigned_to(): void
    {
        Bus::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        Tenancy::useId($seller->organization_id);
        $customer->update(['assigned_to' => null]);

        $this->inbound($customer, 'Consegue me mandar a proposta?', now()->subHours(2));

        Tenancy::forget();

        $this->artisan('assistant:scan-pending-requests')->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    /**
     * Only the customer's own messages open the question. Our own outbound
     * traffic is what *answers* one, and reading it as a request would make
     * every conversation a candidate forever.
     */
    public function test_an_outbound_message_alone_is_not_a_reason_to_read(): void
    {
        Bus::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->outbound($customer, 'Segue a proposta em anexo', now()->subHours(2));

        Tenancy::forget();

        $this->artisan('assistant:scan-pending-requests')->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    public function test_the_dry_run_queues_nothing(): void
    {
        Bus::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->inbound($customer, 'Consegue me mandar a proposta?', now()->subHours(2));

        Tenancy::forget();

        $this->artisan('assistant:scan-pending-requests', ['--dry-run' => true])
            ->expectsOutputToContain('Marcos Silva')
            ->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    // --------------------------------------------------------- doing the work

    public function test_it_writes_the_request_as_a_task_with_the_deadline_the_customer_named(): void
    {
        $this->fakeFinding([
            'title' => 'Enviar a proposta revisada',
            'description' => 'O cliente pediu a proposta com o desconto discutido.',
            'quote' => 'consegue me mandar revisada até sexta?',
            'message' => 1,
            'deadline' => 'até sexta',
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        // Back inside the tenant to read: `withoutGlobalScopes()` turns off the
        // Eloquent scope and nothing else — the RLS policy still filters, so a
        // read with no organization entered comes back empty.
        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        $this->assertSame('Enviar a proposta revisada', $entry->title);
        $this->assertSame(AgendaEntryKind::Task, $entry->kind);
        $this->assertSame(AgendaEntrySource::Auto, $entry->source);
        $this->assertNull($entry->created_by);
        $this->assertSame('2026-09-18', $entry->due_date->toDateString());

        // The customer's own words survive into the description, which is what
        // lets somebody decide in two seconds whether the machine understood.
        $this->assertStringContainsString('consegue me mandar revisada até sexta?', $entry->description);
    }

    /**
     * The model quotes a phrase; it never resolves a date. Everything
     * `DueDate`'s docblock says applies twice as hard here, because nobody is
     * reading the answer back before it is written.
     */
    /**
     * The deadline counts from the day the sentence was sent, as a highlight's
     * and an appointment's do. A first reading has no watermark and reaches a
     * week back: "amanhã" in Saturday's message is Sunday — gone by, which is
     * the promise "Para decidir hoje" asks about — not the Wednesday after the
     * Tuesday it was first read on.
     */
    public function test_the_deadline_counts_from_the_day_the_sentence_was_sent(): void
    {
        $this->fakeFinding(['title' => 'Mandar o boleto', 'quote' => 'te mando o boleto amanhã', 'deadline' => 'amanhã']);

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->inbound($customer, 'Pode deixar, te mando o boleto amanhã', Carbon::parse('2026-09-12 10:00'));

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        $this->assertSame('2026-09-13', $entry->due_date->toDateString());
        $this->assertTrue($entry->due_quoted);
    }

    public function test_a_request_with_no_deadline_lands_three_days_out(): void
    {
        $this->fakeFinding(['title' => 'Retornar a ligação', 'deadline' => null]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(
            now()->addDays(RecordPendingRequests::DEFAULT_DUE_DAYS)->toDateString(),
            AgendaEntry::sole()->due_date->toDateString(),
        );
        $this->assertTrue(AgendaEntry::sole()->dueWasGuessed());
    }

    /**
     * The one case where the parser is right and its answer is still wrong.
     *
     * `DueDate` rolls a date that has gone by forward to next year, because
     * somebody *typing* "10/09" on the 15th is planning. Quoted out of a
     * conversation the same phrase means the tenth that just went — and taking
     * the parser at its word would file the task in 2027, where nothing would
     * ever show it again. Out of the believable window, so it falls back to
     * D+3, exactly like a request with no date at all.
     */
    /**
     * "Agora" used to land three days out: the audit of 2026-11-08 found it in
     * 3 of the 14 entries that got the fallback.
     */
    public function test_a_request_for_now_is_due_today(): void
    {
        $this->fakeFinding(['title' => 'Mandar o boleto', 'deadline' => 'daqui a pouco']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        $this->assertSame(now()->toDateString(), $entry->due_date->toDateString());
        $this->assertFalse($entry->dueWasGuessed());
    }

    public function test_the_model_is_told_that_now_is_a_deadline(): void
    {
        $this->fakeFinding();

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->agent->instructions(), '"agora", "daqui a pouco"'));
    }

    public function test_a_deadline_that_rolled_into_next_year_is_not_believed(): void
    {
        $this->fakeFinding(['title' => 'Enviar o contrato', 'deadline' => '10/09']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(
            now()->addDays(RecordPendingRequests::DEFAULT_DUE_DAYS)->toDateString(),
            AgendaEntry::sole()->due_date->toDateString(),
        );
        $this->assertTrue(AgendaEntry::sole()->dueWasGuessed(), 'a date not believed is not a date said');
    }

    /**
     * The other side of that window: a date a few days out is exactly what a
     * customer names, and it has to survive intact.
     */
    public function test_a_date_a_few_days_out_is_taken_at_its_word(): void
    {
        $this->fakeFinding(['title' => 'Enviar o contrato', 'deadline' => 'dia 20']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame('2026-09-20', AgendaEntry::sole()->due_date->toDateString());
        $this->assertFalse(AgendaEntry::sole()->dueWasGuessed());
    }

    public function test_an_hour_the_customer_named_rides_along(): void
    {
        $this->fakeFinding(['title' => 'Ligar de volta', 'deadline' => 'amanhã às 9 da manhã']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        $this->assertSame('2026-09-16', $entry->due_date->toDateString());
        $this->assertSame('09:00', $entry->time());
    }

    /**
     * "18h" said before 18:00 means that day, not three days out with 18:00
     * attached, as a guess.
     */
    public function test_an_hour_with_no_day_is_the_day_it_was_said_when_it_is_still_ahead(): void
    {
        // The request in `conversation()` was sent at 11:30.
        $this->fakeFinding(['title' => 'Separar o pedido', 'deadline' => '18h']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        $this->assertSame('2026-09-15', $entry->due_date->toDateString());
        $this->assertSame('18:00', $entry->time());
        $this->assertFalse($entry->dueWasGuessed());
    }

    /**
     * "Às 9h" said at 11:30 could be tomorrow or this morning, so no day is read
     * into it.
     */
    public function test_an_hour_already_gone_by_when_it_was_said_names_no_day(): void
    {
        $this->fakeFinding(['title' => 'Separar o pedido', 'deadline' => 'às 9h']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertTrue(AgendaEntry::sole()->dueWasGuessed());
    }

    /**
     * A duplicate dispatch costs nothing.
     *
     * The queue can genuinely produce one: a backlog stretching past the
     * sweep's half hour lets the next run select the same candidate before the
     * first job has moved the watermark. The second job has to notice on its
     * own — by the mark, not by luck of scheduling — or every backlog turns
     * into doubled model calls.
     */
    public function test_a_duplicate_dispatch_reads_nothing_and_pays_nothing(): void
    {
        TunedAgent::fake([json_encode(['pending' => []])]);

        [$seller, $customer] = $this->conversation();

        Tenancy::useId($seller->organization_id);
        $customer->update([
            'pending_requests_covered_until' => Interaction::latest('occurred_at')->first()->occurred_at,
        ]);

        $this->readConversation($seller, $customer);

        TunedAgent::assertNeverPrompted();
    }

    /**
     * The job re-checks what the sweep already checked, because minutes pass on
     * a queue.
     *
     * A customer who wrote again while the job waited is mid conversation.
     * Reading now would spend a call on a question that has not finished being
     * asked — and the watermark stays put, so the whole exchange is read once,
     * later, together.
     */
    public function test_a_conversation_that_woke_up_on_the_queue_is_left_for_the_next_sweep(): void
    {
        $this->fakeFinding(['title' => 'Enviar a proposta']);

        [$seller, $customer] = $this->conversation();

        $this->inbound($customer, 'Oi, conseguiu ver?', now()->subMinutes(2));

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, AgendaEntry::count());
        $this->assertNull($customer->fresh()->pending_requests_covered_until);
        TunedAgent::assertNeverPrompted();
    }

    /**
     * The provenance link is what answers "why is this on my agenda?". Out of
     * range is dropped rather than clamped: a wrong link is worse than none,
     * because none at least says so.
     */
    public function test_the_message_index_is_mapped_back_and_a_wrong_one_is_dropped(): void
    {
        $this->fakeFinding(['title' => 'Enviar a proposta', 'message' => 1]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $first = Interaction::oldest('occurred_at')->first();

        $this->assertSame($first->id, AgendaEntry::sole()->interaction_id);

        AgendaEntry::query()->delete();
        Customer::where('id', $customer->id)->update(['pending_requests_covered_until' => null]);

        // A different request on the second pass, and deliberately so: the
        // first one is still in `known()` — soft-deleted, which is exactly the
        // state the duplicate check treats as an answer — so repeating its
        // title here would write nothing and this test would be measuring the
        // wrong thing.
        $this->fakeFinding(['title' => 'Ligar para a Marina', 'message' => 99]);
        Tenancy::forget();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $this->assertNull(AgendaEntry::sole()->interaction_id);
    }

    /**
     * The whole reason the watermark exists. The sweep runs every half hour
     * against the same conversation; without it the salesperson gets the same
     * task forty-eight times a day, each one paid for.
     */
    public function test_a_second_pass_over_the_same_conversation_writes_nothing_and_pays_nothing(): void
    {
        $this->fakeFinding(['title' => 'Enviar a proposta revisada']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $this->assertSame(1, AgendaEntry::count());
        Tenancy::forget();

        // The command is what decides whether to pay for a second reading, so
        // this goes through the selection rather than straight to the job.
        Bus::fake();
        $this->artisan('assistant:scan-pending-requests')->assertSuccessful();
        Bus::assertNothingDispatched();
    }

    /**
     * It advances whether or not anything was found: "I read up to here" is a
     * fact about the reading, not about the result. Without this, a
     * conversation with nothing hanging in it is re-read every half hour
     * forever.
     */
    public function test_the_watermark_moves_even_when_nothing_was_found(): void
    {
        TunedAgent::fake([json_encode(['pending' => []])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, AgendaEntry::count());
        $this->assertNotNull($customer->fresh()->pending_requests_covered_until);
    }

    /**
     * A model that finds eight pending requests in fifteen messages has
     * misunderstood the question, and what it costs is the salesperson's
     * morning list.
     */
    public function test_it_refuses_to_write_more_than_three_from_one_conversation(): void
    {
        TunedAgent::fake([json_encode(['pending' => array_map(
            fn (int $n) => ['title' => "Pendência {$n}", 'deadline' => null],
            range(1, 8),
        )])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $this->assertSame(3, AgendaEntry::count());
    }

    /**
     * An empty list is the expected answer most of the time — a conversation
     * with nothing hanging in it. Treating it as a refusal would fail the job
     * and retry a call that was already right.
     */
    public function test_an_empty_answer_is_not_a_failure(): void
    {
        TunedAgent::fake([json_encode(['pending' => []])]);

        [$seller, $customer] = $this->conversation();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $this->assertSame(0, AgendaEntry::count());
    }

    /**
     * The same empty answer, with the model explaining itself first.
     *
     * Production, on a conversation of nothing but `[mensagem não suportada]`:
     * a sentence saying there was no text to read, and `{"pending": []}` fenced
     * underneath — correct, and refused, because the fence was only ever
     * stripped at position zero. What that cost is not the retry: it is
     * `DetectPendingRequests::failed()` moving the watermark, so the
     * conversation is never read again.
     */
    public function test_an_empty_answer_survives_the_prose_in_front_of_it(): void
    {
        TunedAgent::fake([
            'Não há conteúdo textual nas mensagens (todas aparecem como "mensagem '
            .'não suportada"), então não é possível identificar nenhum pedido '
            ."concreto do cliente.\n\n```json\n"
            .json_encode(['pending' => []])
            ."\n```",
        ]);

        [$seller, $customer] = $this->conversation();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $this->assertSame(0, AgendaEntry::count());
        $this->assertNotNull($customer->fresh()->pending_requests_covered_until);
    }

    /**
     * The model is shown what is already written down — including what has been
     * ticked off, because a task somebody completed is a request that was
     * *handled* and its messages are still in the window.
     */
    public function test_the_model_is_told_what_is_already_on_the_agenda(): void
    {
        $this->fakeFinding(['title' => 'Algo novo']);

        [$seller, $customer] = $this->conversation();

        Tenancy::useId($seller->organization_id);
        $customer->agendaEntries()->create([
            'kind' => AgendaEntryKind::Task,
            'title' => 'Enviar a proposta revisada',
            'due_date' => now()->addDay()->toDateString(),
            'done' => true,
            'source' => AgendaEntrySource::Auto,
        ]);
        Tenancy::forget();

        $this->readConversation($seller, $customer);

        TunedAgent::assertPrompted(
            fn ($prompt) => str_contains($prompt->prompt, 'Enviar a proposta revisada')
                && str_contains($prompt->prompt, 'Já está na agenda'),
        );
    }

    public function test_the_call_is_billed_to_akop_under_its_own_feature(): void
    {
        $this->fakeFinding(['title' => 'Enviar a proposta']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(
            UsageFeature::PendingRequest,
            UsageEvent::sole()->feature,
        );
    }

    /**
     * `QUEUE_CONNECTION=sync` runs the job inside the request that dispatched
     * it, where a tenant is already set — so a job that is broken on a real
     * worker would pass. Every run here forgets the tenant first, and this
     * asserts the job puts nothing back.
     */
    public function test_the_job_leaves_no_tenant_behind(): void
    {
        $this->fakeFinding(['title' => 'Enviar a proposta']);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->assertNull(Tenancy::current());
    }

    /**
     * A conversation the model cannot read is marked as read anyway, which is
     * the opposite of what the other jobs here do.
     *
     * The sweep picks candidates by "has unread inbound messages", so a
     * conversation that makes the model answer in prose is not retried three
     * times — it is retried three times *every half hour, forever*, on AKOP's
     * own bill, for the same answer.
     */
    public function test_a_conversation_that_cannot_be_read_stops_being_retried(): void
    {
        [$seller, $customer] = $this->conversation();

        Tenancy::forget();

        (new DetectPendingRequests($seller->organization_id, $customer->id))
            ->failed(new \RuntimeException('modelo respondeu em prosa'));

        Tenancy::useId($seller->organization_id);

        $this->assertNotNull($customer->fresh()->pending_requests_covered_until);
    }

    // ------------------------------------------------- the other direction

    /**
     * The half nobody else does: what the *customer* said they would do.
     *
     * It is a `Promise`, not a `Task`, and the distinction is the point rather
     * than a label. "Retorno da Marina sobre o sócio" is not something the
     * salesperson owes — putting it on the same list as what they do owe is how
     * both lists stop being read.
     */
    public function test_a_commitment_the_customer_made_is_written_as_a_promise(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [],
            'promises' => [[
                'title' => 'Retorno do Marcos sobre o sócio',
                'description' => 'O cliente disse que falaria com o sócio.',
                'quote' => 'vou falar com meu sócio e te respondo segunda',
                'message' => 1,
                'deadline' => null,
            ]],
        ])]);

        [$seller, $customer] = $this->conversation();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        $this->assertSame(AgendaEntryKind::Promise, $entry->kind);
        $this->assertSame(AgendaEntrySource::Auto, $entry->source);
        $this->assertSame('Retorno do Marcos sobre o sócio', $entry->title);

        // A promise is kept or it is not, so it is completable like a task —
        // and the `agenda_entries_events_are_never_done` constraint has to
        // agree, which is what actually writing `done` proves.
        $this->assertTrue($entry->kind->completable());
        $entry->update(['done' => true]);
        $this->assertTrue($entry->fresh()->done);
    }

    /**
     * The customer's own sentence survives into the description.
     *
     * Same argument as for a pending request, and it bites harder here: an
     * entry asserting that somebody promised something is one a salesperson
     * will repeat back to them. Being able to read the words in two seconds is
     * what stops that being a guess.
     */
    public function test_a_promise_carries_the_words_that_prove_it(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [],
            'promises' => [[
                'title' => 'Retorno do Marcos sobre o sócio',
                'description' => 'O cliente disse que falaria com o sócio.',
                'quote' => 'vou falar com meu sócio e te respondo segunda',
                'message' => 1,
                'deadline' => 'segunda',
            ]],
        ])]);

        [$seller, $customer] = $this->conversation();
        $first = Interaction::where('customer_id', $customer->id)->oldest('occurred_at')->first();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        $this->assertStringContainsString('vou falar com meu sócio', (string) $entry->description);
        $this->assertSame($first->id, $entry->interaction_id);

        // Monday after Tuesday 15/09, resolved by `Moment` and never by the
        // model — the same rule the pending half is held to.
        $this->assertSame('2026-09-21', $entry->due_date->toDateString());
    }

    /**
     * The ceiling is per list, not shared.
     *
     * A conversation can legitimately leave both sides owing something. Under
     * one shared cap a chatty pending list would silently eat the promise,
     * which is the more useful of the two precisely because nothing else
     * records it.
     */
    public function test_the_two_directions_are_capped_apart(): void
    {
        $item = fn (string $title) => [
            'title' => $title,
            'description' => 'Descrição.',
            'quote' => 'trecho',
            'message' => 1,
            'deadline' => null,
        ];

        TunedAgent::fake([json_encode([
            'pending' => collect(range(1, 4))->map(fn ($n) => $item("Tarefa {$n}"))->all(),
            'promises' => collect(range(1, 4))->map(fn ($n) => $item("Promessa {$n}"))->all(),
        ])]);

        [$seller, $customer] = $this->conversation();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(3, AgendaEntry::where('kind', AgendaEntryKind::Task)->count());
        $this->assertSame(3, AgendaEntry::where('kind', AgendaEntryKind::Promise)->count());
    }

    /**
     * An item whose own "reason" contradicts its list is not written, in either
     * direction.
     *
     * "Me manda as medidas" filed as the promise "Receber as medidas". The
     * model is asked why the item exists before it picks the list; when the two
     * disagree, neither reading is safe.
     */
    public function test_an_item_filed_against_its_own_reason_is_not_written(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [
                $this->item('Retorno da reunião', ['reason' => 'cliente_prometeu']),
                $this->item('Enviar a proposta revisada', ['reason' => 'cliente_pediu']),
            ],
            'promises' => [
                $this->item('Receber as medidas', ['reason' => 'Cliente_Pediu']),
                $this->item('Retorno do Marcos sobre o sócio', ['reason' => 'cliente_prometeu']),
            ],
        ])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertEqualsCanonicalizing(
            ['Enviar a proposta revisada', 'Retorno do Marcos sobre o sócio'],
            AgendaEntry::pluck('title')->all(),
        );
    }

    /**
     * A reason the quoted sentence does not carry is not believed: the
     * salesperson's promise has to be the salesperson's words, and a
     * customer's request the customer's.
     */
    public function test_an_item_whose_reason_is_not_who_wrote_the_quote_is_not_written(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [
                // [1] is the customer's question, [2] the salesperson's reply.
                $this->item('Enviar a proposta revisada', ['reason' => 'vendedor_prometeu', 'message' => 1]),
                $this->item('Mandar o retorno prometido', ['reason' => 'cliente_pediu', 'message' => 2]),
                $this->item('Dar retorno sobre a proposta', ['reason' => 'vendedor_prometeu', 'message' => 2]),
            ],
            'promises' => [],
        ])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame('Dar retorno sobre a proposta', AgendaEntry::sole()->title);
    }

    /**
     * A promise quoted from the salesperson is the salesperson's request read
     * as the customer's answer, with the customer never having said yes to it.
     */
    public function test_a_promise_quoted_from_the_salesperson_is_not_written(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [],
            // [2] is the salesperson's "Vou ver aqui e te falo".
            'promises' => [$this->item('Retorno do Marcos sobre a proposta', ['message' => 2])],
        ])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, AgendaEntry::count());
    }

    /**
     * A note the salesperson logged has no direction, and a promise read out of
     * one is real: "cliente disse que paga segunda", typed after a call, is the
     * customer's commitment in somebody else's words.
     */
    public function test_a_promise_from_a_logged_note_is_written(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [],
            'promises' => [$this->item('Pagamento do Marcos', ['reason' => 'cliente_prometeu', 'message' => 3])],
        ])]);

        [$seller, $customer] = $this->conversation();

        Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $seller->id,
            'type' => InteractionType::Note,
            'content' => 'Cliente disse por telefone que paga segunda.',
            'occurred_at' => now()->subHour(),
            'metadata' => ['source' => Interaction::SOURCE_MANUAL],
        ]);

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame('Pagamento do Marcos', AgendaEntry::sole()->title);
    }

    /**
     * Refused before the cap, so a refused item does not take the place of one
     * that would have been written.
     */
    public function test_a_refused_item_does_not_count_against_the_cap(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [
                $this->item('Retorno da reunião', ['reason' => 'cliente_prometeu']),
                ...collect(range(1, 3))->map(fn ($n) => $this->item("Tarefa {$n}"))->all(),
            ],
            'promises' => [],
        ])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertEqualsCanonicalizing(['Tarefa 1', 'Tarefa 2', 'Tarefa 3'], AgendaEntry::pluck('title')->all());
    }

    // ------------------------------------------- the same thing, twice over

    /**
     * The bug this section exists for: three lines on one agenda saying the
     * same thing.
     *
     * The window slides. A long negotiation is read again every time it goes
     * quiet for ten minutes, over messages that overlap the last reading — so
     * the same commitment is extracted on each pass, worded a little
     * differently. The watermark does not help: it decides whether to read at
     * all, and the answer here is legitimately yes, because there are new
     * messages.
     *
     * Each title comes from a separate model call over a window overlapping the
     * last. No model is asked about any of it here: the answers arrive with
     * `duplicate_of` null, exactly as the ones that caused the bug did.
     *
     * Every later reading is built out of the same old sentence, so neither is
     * written: the first pass already turned it into the entry they match.
     * This used to assert three rows and two flags, and that was the bug the
     * second report was about — one more line per pause in the conversation,
     * each a question somebody had to answer.
     */
    public function test_the_same_commitment_reworded_on_a_later_pass_reaches_the_agenda_once(): void
    {
        TunedAgent::fake([
            $this->finding(['title' => 'Executar a instalação no galpão', 'deadline' => 'hoje']),
            $this->finding(['title' => 'Realizar a instalação no galpão', 'deadline' => 'domingo']),
            $this->finding(['title' => 'Realizar a instalação no galpão', 'deadline' => 'domingo']),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::sole();

        // The first reading is the one that stands, down to the day: "domingo"
        // is later than the "hoje" already written, and a later date is refused
        // — it re-resolves against whatever today is, so an entry that accepted
        // one would walk itself forward a Sunday at a time and never come up as
        // overdue.
        $this->assertSame('Executar a instalação no galpão', $entry->title);
        $this->assertSame(now()->toDateString(), $entry->due_date->toDateString());
        $this->assertNull($entry->duplicate_of_id);
    }

    /**
     * The repeat neither the words nor the model gave away.
     *
     * Two titles for one request, far apart on the text measure and with no
     * `duplicate_of` from the model. The source message is what they share, and
     * it is the one signal that is not a judgement.
     */
    public function test_a_sentence_read_again_under_a_new_title_is_caught_by_its_source(): void
    {
        TunedAgent::fake([
            $this->finding(['title' => 'Agendar e realizar medição da sala comercial do cliente']),
            $this->finding(['title' => 'Agendar data e horário para medir a sala']),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(
            'Agendar e realizar medição da sala comercial do cliente',
            AgendaEntry::sole()->title,
        );
    }

    /**
     * A new message about something still on the agenda adds no line, like a
     * seller answering "vou fazer" to a request already written down.
     */
    public function test_a_new_message_about_an_open_task_writes_nothing(): void
    {
        TunedAgent::fake([
            $this->finding(),
            // [3] is the message that arrived after the first pass.
            $this->finding(['title' => 'Mandar a proposta revisada', 'message' => 3]),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(1, AgendaEntry::count());
    }

    /**
     * Something already answered is a different matter: a new message about it
     * is information, so it is written, and asks.
     *
     * @param  'done'|'deleted'  $answer
     */
    #[DataProvider('answers')]
    public function test_a_new_message_about_an_answered_task_is_written_and_flagged(string $answer): void
    {
        TunedAgent::fake([
            $this->finding(),
            $this->finding(['title' => 'Mandar a proposta revisada', 'message' => 3]),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $original = AgendaEntry::sole();
        $answer === 'done' ? $original->update(['done' => true]) : $original->delete();

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame($original->id, AgendaEntry::whereNotNull('duplicate_of_id')->sole()->duplicate_of_id);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function answers(): array
    {
        return ['ticked off' => ['done'], 'thrown away' => ['deleted']];
    }

    /**
     * A task and a promise with one title are two people owing each other
     * something, and only the text measure ignores which is which.
     */
    public function test_a_promise_titled_like_an_open_task_is_still_written(): void
    {
        $this->fakeFinding(['title' => 'Enviar a proposta revisada']);

        [$seller, $customer] = $this->conversation();
        $promise = $this->existing($customer, 'Enviar a proposta revisada');
        $promise->update(['kind' => AgendaEntryKind::Promise]);

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(2, AgendaEntry::count());
        $this->assertSame($promise->id, AgendaEntry::whereNotNull('duplicate_of_id')->sole()->duplicate_of_id);
    }

    /**
     * With no message to judge it by, the title alone still says it is the
     * open task again.
     */
    public function test_a_later_item_with_no_source_message_does_not_repeat_an_open_task(): void
    {
        TunedAgent::fake([
            $this->finding(),
            $this->finding(['title' => 'Enviar proposta revisada', 'message' => 99]),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(1, AgendaEntry::count());
    }

    /**
     * One sentence can carry a promise and a request, and the same source does
     * not make them one entry: "vou falar com o sócio — e me manda a proposta"
     * is something the customer owes and something the salesperson owes.
     */
    public function test_the_same_sentence_read_in_the_other_direction_is_not_a_repeat(): void
    {
        TunedAgent::fake([
            $this->finding(),
            json_encode(['pending' => [], 'promises' => [[
                'title' => 'Retorno do Marcos sobre o sócio',
                'description' => 'O cliente disse que falaria com o sócio.',
                'quote' => 'consegue me mandar revisada até sexta?',
                'message' => 1,
                'deadline' => null,
                'duplicate_of' => null,
            ]]]),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(2, AgendaEntry::notADuplicate()->count());
    }

    /**
     * And the half they do not.
     *
     * "Executar a instalação no galpão" and "Deixar tudo montado lá" are one
     * commitment with one word in common, which scores far below anything a
     * text measure could act on without deleting real requests. So the model is
     * asked — it is shown the agenda numbered `A1`, `A2`, … and names the entry
     * its item is already covered by. PHP applies that answer; the model is not
     * trusted to have quietly left the item out.
     */
    public function test_a_restatement_the_words_do_not_give_away_is_caught_by_the_model(): void
    {
        TunedAgent::fake([
            $this->finding(['title' => 'Executar a instalação no galpão']),
            $this->finding(['title' => 'Deixar tudo montado lá', 'duplicate_of' => 'A1']),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame('Executar a instalação no galpão', AgendaEntry::sole()->title);
    }

    /**
     * The direction that costs more to get wrong.
     *
     * A duplicate is noise on a list; a request wrongly read as one is a
     * customer's question deleted without anybody being told. A second pass
     * that finds something genuinely different still writes it.
     *
     * Out of the new message, [3]. Out of the old one it would share a source
     * with the entry already written, and a second request in a sentence the
     * first pass already read is the one case knowingly given up — see
     * `RecordPendingRequests::rereads()`.
     */
    public function test_a_genuinely_different_request_on_a_later_pass_is_still_written(): void
    {
        TunedAgent::fake([
            $this->finding(['title' => 'Enviar a proposta revisada']),
            $this->finding(['title' => 'Enviar o contrato assinado', 'message' => 3]),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(2, AgendaEntry::notADuplicate()->count());
    }

    /**
     * Where the line falls, measured rather than asserted.
     *
     * `RecordPendingRequests::TITLE_OVERLAP` is 0.80 because these pairs put a
     * gap there and nothing in it: a restatement scores 0.80 or better, and two
     * tasks that differ in what they are about stop at 0.667. "a qualifier
     * added" is the threshold itself at exactly 0.80, so it is the row that
     * moves first if the number does.
     *
     * **The two rows to read together are "a synonym verb" and "another
     * proposal".** On raw words they are both 0.667, which is why the first
     * version of this shipped catching neither — the installation was the
     * reported bug and the proposal must be written, and no threshold tells
     * them apart. `RecordPendingRequests::VERBS` is what does: a synonym verb
     * over the same object is one task, the same verb over a different object
     * is two. Take that table away and this provider goes red on both sides at
     * once.
     *
     * `similar_text()` cannot draw the line either: over the same pairs it
     * scores "Enviar a proposta revisada"/"Enviar a proposta comercial" at 0.78
     * and "Ligar para o cliente amanhã"/"Ligar para o cliente" at 0.79 — a
     * different task above a real restatement. That is why the measure is words
     * in common and not characters.
     */
    #[DataProvider('restatements')]
    public function test_where_the_line_falls_between_a_restatement_and_another_task(
        string $existing,
        string $found,
        bool $written,
    ): void {
        $this->fakeFinding(['title' => $found]);

        [$seller, $customer] = $this->conversation();
        $this->existing($customer, $existing);

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        // What the measurement decides is whether the second one reaches the
        // agenda at all: the first is still open.
        $this->assertSame($written ? 2 : 1, AgendaEntry::count());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function restatements(): array
    {
        return [
            'a synonym verb' => ['Executar a instalação no galpão', 'Realizar a instalação no galpão', false],
            'another verb for sending' => ['Enviar a proposta revisada', 'Mandar a proposta revisada', false],
            'an article dropped' => ['Enviar a proposta revisada', 'Enviar proposta revisada', false],
            'a preposition swapped' => ['Realizar a instalação no galpão', 'Realizar a instalação do galpão', false],
            'the same words, reordered' => ['Enviar a proposta revisada', 'Proposta revisada: enviar', false],
            'an accent the model dropped' => ['Executar a instalação', 'Executar a instalacao', false],
            'a qualifier added' => ['Ligar para o cliente', 'Ligar para o cliente amanhã', false],

            'another thing to send' => ['Enviar a proposta revisada', 'Enviar o contrato assinado', true],
            'another proposal' => ['Enviar a proposta revisada', 'Enviar a proposta comercial', true],
            'another person to call' => ['Ligar para o cliente', 'Ligar para a Marina', true],
            'another task about the same subject' => ['Executar a instalação no galpão', 'Enviar o orçamento da instalação', true],
            'calling is not meeting' => ['Ligar para o cliente', 'Agendar reunião com o cliente', true],
        ];
    }

    /**
     * A number that names no entry is not an answer, and it is read as "no".
     *
     * The same call `messageId()` makes, with the consequence running the other
     * way: a wrong provenance is a link nobody can follow, and a wrong
     * duplicate is a request thrown away. So anything that is not plainly one
     * of the entries it was shown leaves the item to the text measure.
     */
    public function test_a_duplicate_of_that_points_at_nothing_is_not_believed(): void
    {
        $this->fakeFinding(['title' => 'Enviar o contrato assinado', 'duplicate_of' => 'A9']);

        [$seller, $customer] = $this->conversation();
        $this->existing($customer, 'Enviar a proposta revisada');

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(2, AgendaEntry::notADuplicate()->count());
    }

    /**
     * The entries are labelled, because the answer has to point at one.
     *
     * `A1` and not `[1]`: the messages in the same prompt are numbered too, and
     * a bare number answered against the wrong list would name a real row and
     * mean nothing.
     */
    public function test_the_agenda_it_is_shown_is_labelled_for_the_answer_it_has_to_give(): void
    {
        $this->fakeFinding(['title' => 'Algo novo']);

        [$seller, $customer] = $this->conversation();
        $this->existing($customer, 'Enviar a proposta revisada');

        $this->readConversation($seller, $customer);

        TunedAgent::assertPrompted(
            fn ($prompt) => str_contains($prompt->prompt, '[A1] Enviar a proposta revisada')
                && str_contains($prompt->prompt, 'duplicate_of'),
        );
    }

    /**
     * One answer can restate itself.
     *
     * Each list is capped on its own and then the two are merged, so nothing
     * upstream compares a pending item against a promise — and one conversation
     * has produced the same sentence in both. The check therefore grows as it
     * writes rather than reading a list fixed before the loop.
     */
    public function test_the_same_item_returned_twice_in_one_answer_is_written_once(): void
    {
        $item = fn (string $title) => [
            'title' => $title,
            'description' => 'Descrição.',
            'quote' => 'trecho',
            'message' => 1,
            'deadline' => null,
            'duplicate_of' => null,
        ];

        TunedAgent::fake([json_encode([
            'pending' => [$item('Realizar a instalação no galpão'), $item('Realizar a instalação do galpão')],
            'promises' => [],
        ])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame('Realizar a instalação no galpão', AgendaEntry::sole()->title);
    }

    /**
     * The model is told where the last reading stopped.
     *
     * This is the cause rather than the symptom. The window reaches back past
     * the watermark on purpose — a request only reads as unanswered next to
     * whatever the salesperson said after it — so every pass re-reads messages
     * it has already been asked about, with nothing saying which. The line is
     * what says which.
     */
    public function test_the_model_is_shown_where_the_last_reading_stopped(): void
    {
        TunedAgent::fake([$this->finding(), $this->finding(['title' => 'Ligar para a Marina'])]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        // The mark falls between the exchange the first pass read and the
        // message that arrived afterwards — and not at the top, which would
        // say the whole window was new.
        TunedAgent::assertPrompted(function ($prompt) {
            $mark = mb_strpos($prompt->prompt, 'lido até aqui');
            $old = mb_strpos($prompt->prompt, 'Vou ver aqui e te falo');
            $new = mb_strpos($prompt->prompt, 'conseguiu adiantar');

            return $mark !== false && $old < $mark && $mark < $new;
        });
    }

    /**
     * A first reading has nothing behind it, and says nothing.
     *
     * A line at the very top would be a statement that the whole window is new,
     * which is true and useless — and one drawn where there is no previous pass
     * would be a lie about a reading that never happened.
     */
    public function test_a_first_reading_is_not_marked_at_all(): void
    {
        $this->fakeFinding();

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        TunedAgent::assertPrompted(
            fn ($prompt) => ! str_contains($prompt->prompt, 'lido até aqui na leitura anterior'),
        );
    }

    /**
     * The one thing a discarded duplicate is allowed to change.
     *
     * This is the other half of the same bug. The installation was booked
     * for Sunday and the customer then asked for it today if there was a window
     * — read on a later pass, as a restatement of the entry already on the
     * agenda. Dropping that outright leaves a task due Sunday for something the
     * customer expects today, which is worse than the duplicate it replaced.
     */
    public function test_a_deadline_the_customer_brought_forward_moves_the_entry(): void
    {
        TunedAgent::fake([
            $this->finding(['title' => 'Realizar a instalação no galpão', 'deadline' => 'domingo']),
            $this->finding(['title' => 'Executar a instalação no galpão', 'deadline' => 'hoje']),
        ]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        $this->assertSame('2026-09-20', AgendaEntry::notADuplicate()->sole()->due_date->toDateString());

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $entry = AgendaEntry::notADuplicate()->sole();

        $this->assertSame(now()->toDateString(), $entry->due_date->toDateString());
        $this->assertSame('Realizar a instalação no galpão', $entry->title);
    }

    /**
     * The text match ignores the kind, and the day must not cross it: "te
     * mando o CNPJ amanhã" is the customer's promise, not an earlier day for
     * the seller's own task about the CNPJ. The promise is still written,
     * flagged as the copy it looks like; the task keeps its day.
     */
    public function test_a_promise_does_not_move_a_task_it_merely_restates(): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [],
            'promises' => [[
                'title' => 'Enviar o CNPJ',
                'reason' => 'cliente_prometeu',
                'description' => 'O cliente disse que manda o CNPJ.',
                'quote' => 'te mando o CNPJ hoje',
                'message' => 1,
                'deadline' => 'hoje',
                'duplicate_of' => null,
            ]],
        ])]);

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->inbound($customer, 'Beleza, te mando o CNPJ hoje', now()->subHours(2));

        $task = $this->existing($customer, 'Enviar o CNPJ');

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(now()->addDays(2)->toDateString(), $task->fresh()->due_date->toDateString());
        $this->assertSame(AgendaEntryKind::Promise, AgendaEntry::where('duplicate_of_id', $task->id)->sole()->kind);
    }

    /**
     * And it stops at the edge of what the scan itself owns.
     *
     * `known()` carries completed and deleted entries on purpose. Moving the
     * day on one of those is not an update, it is the scan arguing with an
     * answer the salesperson already gave.
     */
    public function test_an_entry_somebody_already_finished_is_not_rescheduled(): void
    {
        $this->fakeFinding(['title' => 'Executar a instalação no galpão', 'deadline' => 'hoje']);

        [$seller, $customer] = $this->conversation();

        $done = $this->existing($customer, 'Realizar a instalação no galpão');
        $done->update(['done' => true]);

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(
            now()->addDays(2)->toDateString(),
            $done->fresh()->due_date->toDateString(),
        );
    }

    /**
     * A suggestion somebody threw away does not come back wearing new words.
     *
     * `known()` carries deleted entries for exactly this, and the text measure
     * reads the same list the prompt does — so a match against a rejected entry
     * is a reason to write nothing, never a reason to keep looking.
     */
    public function test_a_suggestion_that_was_thrown_away_does_not_come_back_reworded(): void
    {
        $this->fakeFinding(['title' => 'Enviar proposta revisada']);

        [$seller, $customer] = $this->conversation();
        $this->existing($customer, 'Enviar a proposta revisada')->delete();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, AgendaEntry::notADuplicate()->count());
    }

    /**
     * And it does not come back on the next pause either.
     *
     * The production loop: an entry is deleted, the conversation moves, the
     * next pass reads the same sentence and writes it again — pointing at the
     * deleted entry, which the panel could not load, so it looked new. Read
     * again, it is now not written at all.
     */
    public function test_a_suggestion_thrown_away_is_not_written_again_by_a_later_pass(): void
    {
        TunedAgent::fake([$this->finding(), $this->finding()]);

        [$seller, $customer] = $this->conversation();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);
        AgendaEntry::sole()->delete();

        $this->conversationMovesOn($customer);
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, AgendaEntry::count());
        $this->assertSame(1, AgendaEntry::onlyTrashed()->count());
    }

    // ------------------------------------------------ what is being sold

    /**
     * A conversation that names a product opens a negócio, on the first step.
     *
     * "Interesse" and not "Negociando": a deal read out of "quanto custa?" is a
     * maybe, and putting maybes straight into the real pipeline is how a board
     * stops being looked at.
     */
    public function test_a_conversation_about_buying_something_opens_a_deal(): void
    {
        $this->fakeReading(deal: ['title' => 'Plano anual — 12 pessoas', 'value' => null]);

        [$seller, $customer] = $this->conversation();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $deal = Deal::sole();

        $this->assertSame('Plano anual — 12 pessoas', $deal->title);
        $this->assertSame(DealStatus::Open, $deal->status);
        $this->assertSame('Interesse', $deal->stage->name);

        // Owned by whoever the customer is assigned to. `auth()->id()` is null
        // on a queue, and a deal owned by nobody appears on no "minha carteira".
        $this->assertSame($seller->id, $deal->user_id);
    }

    /**
     * The same conversation read twice does not open a second one.
     *
     * The sweep re-reads a thread as it grows, so without this every pass would
     * add another card for the same negotiation — and once values arrive, count
     * it again in the pipeline total.
     */
    public function test_an_existing_open_deal_is_enriched_and_not_duplicated(): void
    {
        [$seller, $customer] = $this->conversation();

        Tenancy::useId($seller->organization_id);
        $existing = Deal::start($customer, ['title' => 'Plano anual']);

        $this->fakeReading(deal: [
            'title' => 'Plano anual — 12 pessoas',
            'value' => 12000,
            'value_message' => 1,
            'quote' => 'fica 12 mil no anual?',
        ]);

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(1, Deal::count());
        $this->assertSame($existing->id, Deal::sole()->id);
        $this->assertSame(1_200_000, Deal::sole()->value_cents);
    }

    /**
     * With two negotiations running, nothing is written at all.
     *
     * The conversation names a product and either could be it. Filing it under
     * the wrong one is worse than leaving it alone: a wrong deal gets acted on,
     * a missing one gets asked about.
     */
    public function test_nothing_is_written_when_more_than_one_deal_is_open(): void
    {
        [$seller, $customer] = $this->conversation();

        Tenancy::useId($seller->organization_id);
        Deal::start($customer, ['title' => 'Plano anual']);
        Deal::start($customer, ['title' => 'Vídeo institucional']);

        $this->fakeReading(deal: ['title' => 'Plano anual — 12 pessoas', 'value' => 12000, 'value_message' => 1]);

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(2, Deal::count());
        $this->assertNull(Deal::whereNotNull('value_cents')->first());
    }

    /**
     * An extracted price is a proposal and says so, with the message it came
     * out of, and it never counts as the deal's value.
     */
    public function test_an_extracted_value_is_marked_as_a_proposal(): void
    {
        $this->fakeReading(deal: [
            'title' => 'Plano anual',
            'value' => 12000,
            'value_message' => 1,
            'quote' => 'fica 12 mil no anual?',
        ]);

        [$seller, $customer] = $this->conversation();
        $first = Interaction::where('customer_id', $customer->id)->oldest('occurred_at')->first();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $deal = Deal::sole();

        $this->assertSame(1_200_000, $deal->value_cents);
        $this->assertSame(DealValueSource::Extracted, $deal->value_source);
        $this->assertSame($first->id, $deal->value_interaction_id);
        $this->assertFalse($deal->hasStatedValue());
    }

    /**
     * A figure somebody confirmed is never replaced by a later guess.
     *
     * The conversation is re-read on every sweep, so without the guard a value
     * a person stated on Monday would quietly become whatever the model read on
     * Tuesday.
     */
    public function test_a_stated_value_survives_a_later_reading(): void
    {
        [$seller, $customer] = $this->conversation();

        Tenancy::useId($seller->organization_id);
        $deal = Deal::start($customer, ['title' => 'Plano anual']);
        $deal->priceAt(900_000, DealValueSource::Informed);

        $this->fakeReading(deal: ['title' => 'Plano anual', 'value' => 12000, 'value_message' => 1]);

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $fresh = Deal::sole();

        $this->assertSame(900_000, $fresh->value_cents);
        $this->assertSame(DealValueSource::Informed, $fresh->value_source);
    }

    /**
     * The prices that are not one.
     *
     * A competitor's offer, an instalment and a range all arrive as numbers in
     * a sentence, and the prompt is told to answer null for each. This holds
     * the PHP half of that: anything that is not a plain positive integer is
     * dropped rather than coerced.
     *
     * @param  mixed  $value  what the model put in the field
     */
    #[DataProvider('unusableValues')]
    public function test_a_value_that_is_not_a_plain_amount_is_dropped(mixed $value): void
    {
        $this->fakeReading(deal: ['title' => 'Plano anual', 'value' => $value, 'value_message' => 1]);

        [$seller, $customer] = $this->conversation();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertNull(Deal::sole()->value_cents);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableValues(): array
    {
        return [
            'a formatted string' => ['12.000'],
            'with a currency' => ['R$ 12 mil'],
            'zero' => [0],
            'negative' => [-500],
            'a range the model gave up on' => ['8000-12000'],
            'nothing' => [null],
        ];
    }

    /**
     * No deal named, nothing opened — which is the common case: support, small
     * talk, a delivery, an existing customer chatting.
     */
    public function test_a_conversation_about_nothing_specific_opens_no_deal(): void
    {
        $this->fakeReading(deal: null);

        [$seller, $customer] = $this->conversation();

        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, Deal::count());
    }

    // ------------------------------------------------ disagreeing with it

    /**
     * A suggestion somebody threw away never comes back.
     *
     * Deleting an automatic entry is how a salesperson disagrees with it, and
     * the sweep re-reads the same conversation every half hour. Hidden from
     * `known()`, a rejected entry is offered again — and again — which is
     * exactly how a list stops being read.
     */
    public function test_a_deleted_entry_is_still_shown_to_the_scan(): void
    {
        [$seller, $customer] = $this->conversation();

        Tenancy::useId($seller->organization_id);

        $rejected = AgendaEntry::create([
            'customer_id' => $customer->id,
            'kind' => AgendaEntryKind::Task,
            'title' => 'Enviar a proposta revisada',
            'source' => AgendaEntrySource::Auto,
            'due_date' => now()->addDays(2),
        ]);
        $rejected->delete();

        $this->fakeFinding();

        $this->readConversation($seller, $customer);

        // The prompt named it, which is what stops the model offering it again.
        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Enviar a proposta revisada'));
    }

    /**
     * And the disagreement itself survives, which is the point of the column.
     *
     * Precision can be read off the entries; whether anybody is *reading* them
     * cannot, and that is the answer that decides more. A hard delete made it
     * unreadable five minutes later.
     */
    public function test_throwing_an_entry_away_leaves_a_record_of_it(): void
    {
        [$seller, $customer] = $this->conversation();

        $this->fakeFinding();
        $this->readConversation($seller, $customer);

        Tenancy::useId($seller->organization_id);

        AgendaEntry::sole()->delete();

        $this->assertSame(0, AgendaEntry::count());
        $this->assertSame(1, AgendaEntry::onlyTrashed()->where('source', AgendaEntrySource::Auto)->count());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A seller, a customer and a two-message exchange that has gone quiet.
     *
     * @return array{0: User, 1: Customer}
     */
    private function conversation(): array
    {
        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $this->inbound($customer, 'Consegue me mandar a proposta revisada até sexta?', now()->subHours(3));
        $this->outbound($customer, 'Vou ver aqui e te falo', now()->subHours(2));

        return [$seller, $customer];
    }

    /**
     * Runs the job the way a worker would: with no tenant entered.
     */
    private function readConversation(User $seller, Customer $customer): void
    {
        Tenancy::forget();

        (new DetectPendingRequests($seller->organization_id, $customer->id))
            ->handle(app(RecordPendingRequests::class));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fakeFinding(array $overrides = []): void
    {
        TunedAgent::fake([$this->finding($overrides)]);
    }

    /**
     * One reading's worth of JSON, so a test can stack two of them and drive
     * two passes over the same conversation.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function finding(array $overrides = []): string
    {
        return json_encode(['pending' => [[
            'title' => 'Enviar a proposta revisada',
            'description' => 'O cliente pediu a proposta revisada.',
            'quote' => 'consegue me mandar revisada até sexta?',
            'message' => 1,
            'deadline' => null,
            'duplicate_of' => null,
            ...$overrides,
        ]]]);
    }

    /**
     * One item of either list, for an answer built by hand.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(string $title, array $overrides = []): array
    {
        return [
            'title' => $title,
            'description' => 'Descrição.',
            'quote' => 'trecho',
            'message' => 1,
            'deadline' => null,
            'duplicate_of' => null,
            ...$overrides,
        ];
    }

    /**
     * A new inbound message, which is what makes the conversation worth a
     * second reading: the watermark sits on the last message of the first pass,
     * and this one is past it and quiet again.
     *
     * **Each call has to land later than the last**, and the counter is not
     * decoration. `handle()` returns early when the watermark already covers
     * the window's last message, and it compares with `gte` — so two of these
     * at the same instant make the third pass silently do nothing, and a test
     * driving three readings quietly drives two.
     */
    private function conversationMovesOn(Customer $customer): void
    {
        $this->moved++;

        $this->inbound($customer, "E aí, conseguiu adiantar? ({$this->moved})", now()->subMinutes(90 - 30 * $this->moved));
    }

    /**
     * Something already on the agenda before the scan runs.
     */
    private function existing(Customer $customer, string $title): AgendaEntry
    {
        Tenancy::useId($customer->organization_id);

        return AgendaEntry::create([
            'customer_id' => $customer->id,
            'kind' => AgendaEntryKind::Task,
            'title' => $title,
            'source' => AgendaEntrySource::Auto,
            'due_date' => now()->addDays(2),
        ]);
    }

    /**
     * A whole reading — both lists and the deal — so a test can say only the
     * part it is about.
     *
     * @param  array<string, mixed>|null  $deal
     */
    private function fakeReading(?array $deal = null): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [],
            'promises' => [],
            'deal' => $deal,
        ])]);
    }

    private function seller(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'name' => 'Ana Souza',
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function customer(User $seller, string $name): Customer
    {
        Tenancy::useId($seller->organization_id);

        return Customer::create([
            'name' => $name,
            'assigned_to' => $seller->id,
            'created_by' => $seller->id,
        ]);
    }

    private function inbound(Customer $customer, string $content, Carbon $at): Interaction
    {
        return $this->message($customer, $content, $at, 'in');
    }

    private function outbound(Customer $customer, string $content, Carbon $at): Interaction
    {
        return $this->message($customer, $content, $at, 'out');
    }

    private function message(Customer $customer, string $content, Carbon $at, string $direction): Interaction
    {
        Tenancy::useId($customer->organization_id);

        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $at,
            'metadata' => ['direction' => $direction, 'wa_message_id' => 'wamid.'.uniqid()],
        ]);
    }
}
