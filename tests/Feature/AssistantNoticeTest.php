<?php

namespace Tests\Feature;

use App\Actions\Assistant\NotifySeller;
use App\Actions\Assistant\PairSellerNumber;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\InteractionType;
use App\Enums\MessageStatus;
use App\Jobs\NotifyFailedMessage;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The two proactive notices: the 07:00 agenda digest and the real-time "your
 * message did not arrive" alert.
 *
 * Both run outside a request — one in the scheduler, one on a queue worker — so
 * the tenant invariants matter as much as the copy. `QUEUE_CONNECTION=sync`
 * would run the job inside the request that dispatched it, where a tenant is
 * already set; every test here calls `Tenancy::forget()` first so a job that is
 * broken on a real worker cannot pass.
 */
class AssistantNoticeTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.phone_number_id', 'ASSISTANT-NUMBER-ID');
        config()->set('services.whatsapp.assistant.token', 'assistant-token');
        config()->set('services.whatsapp.assistant.number', '5520999999999');

        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);
    }

    // ----------------------------------------------------------------- digest

    /**
     * Overdue first, then the day in clock order — which is what
     * `AgendaEntry::scopeInAgendaOrder()` produces, so this guards the ordering
     * as much as the copy.
     */
    public function test_the_digest_reads_out_todays_agenda(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Joana Prado', [
            'kind' => AgendaEntryKind::Event,
            'title' => 'Reunião de fechamento',
            'start_time' => '15:00',
        ]);
        $this->entry($seller, 'Marcos Silva', [
            'title' => 'Enviar a proposta revisada',
            'due_date' => now()->subDays(2)->toDateString(),
        ]);

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $this->assertSame('template', $request['type']);
            $this->assertSame('agenda_do_dia_2_link', $request['template']['name']);

            $parameters = array_column($request['template']['components'][0]['parameters'], 'text');

            // One parameter per line: the template puts each behind its own "• ".
            $this->assertSame([
                'Ana',
                'Enviar a proposta revisada (Marcos Silva, atrasada)',
                'Reunião de fechamento (Joana Prado, às 15:00)',
            ], $parameters);

            return true;
        });
    }

    /**
     * The half of the agenda nobody else keeps: what the *customer* said they
     * would do.
     *
     * `AgendaEntry::scopeOnTheDayOf()` filtered on `kind = task` from before
     * promises existed, so one read out of a customer's own words was written,
     * dated, shown on the calendar — and left out of the only message that goes
     * out before the selling day starts. Take
     * `AgendaEntryKind::completableCases()` back to `Task` and this goes red.
     */
    public function test_the_digest_reads_out_a_promise_the_customer_made(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marina Duarte', [
            'kind' => AgendaEntryKind::Promise,
            'title' => 'Retorno da Marina sobre o sócio',
            'source' => AgendaEntrySource::Auto,
        ]);

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $parameters = array_column($request['template']['components'][0]['parameters'], 'text');

            $this->assertSame(['Ana', 'Retorno da Marina sobre o sócio (Marina Duarte)'], $parameters);

            return true;
        });
    }

    /**
     * A promise past its day is not a debt of the salesperson's.
     *
     * Same date arithmetic, opposite owner: "(atrasada)" on a line the customer
     * owes reads as one more thing this person failed to deliver, which is the
     * distinction the two kinds exist to keep.
     */
    public function test_an_overdue_promise_is_not_worded_as_the_sellers_own_debt(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marina Duarte', [
            'kind' => AgendaEntryKind::Promise,
            'title' => 'Retorno da Marina sobre o sócio',
            'due_date' => now()->subDays(2)->toDateString(),
            'source' => AgendaEntrySource::Auto,
            'due_quoted' => true,
        ]);

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $list = $request['template']['components'][0]['parameters'][1]['text'];

            $this->assertStringEndsWith(', não veio)', $list);
            $this->assertStringNotContainsString('atrasada', $list);

            return true;
        });
    }

    /**
     * The audit of 2026-11-08: 14 of 16 automatic dates were the fallback, and
     * the digest called them late. The entry stays on the list; only the
     * accusation goes.
     */
    public function test_a_date_nobody_said_is_listed_but_never_called_late(): void
    {
        $seller = $this->pairedSeller();
        $yesterday = now()->subDay()->toDateString();

        $this->entry($seller, 'Sem Data', ['title' => 'Mandar o orçamento', 'source' => AgendaEntrySource::Auto, 'due_date' => $yesterday]);
        $this->entry($seller, 'Sem Data Promessa', ['title' => 'Retorno dela', 'kind' => AgendaEntryKind::Promise, 'source' => AgendaEntrySource::Auto, 'due_date' => $yesterday]);
        $this->entry($seller, 'Com Data', ['title' => 'Ligar de volta', 'source' => AgendaEntrySource::Auto, 'due_date' => $yesterday, 'due_quoted' => true]);
        $this->entry($seller, 'A Mão', ['title' => 'Visitar a obra', 'due_date' => $yesterday]);

        Tenancy::forget();
        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $parameters = array_column($request['template']['components'][0]['parameters'], 'text');

            // Three are named; the fourth is the "e mais 1 item".
            $this->assertContains('Mandar o orçamento (Sem Data)', $parameters);
            $this->assertContains('Retorno dela (Sem Data Promessa)', $parameters);
            $this->assertContains('Ligar de volta (Com Data, atrasada)', $parameters);
            $this->assertStringNotContainsString('(não veio)', implode(' ', $parameters));

            return true;
        });
    }

    /** Moving the date is choosing one, by a person or on a phrase somebody said. */
    public function test_a_date_moved_after_the_entry_exists_is_no_longer_a_guess(): void
    {
        $seller = $this->pairedSeller();
        $entry = $this->entry($seller, 'Sem Data', ['source' => AgendaEntrySource::Auto]);
        $this->assertTrue($entry->dueWasGuessed());

        $entry->update(['title' => 'Outro título']);
        $this->assertTrue($entry->fresh()->dueWasGuessed(), 'editing something else settles nothing');

        $entry->update(['due_date' => now()->addDays(5)->toDateString()]);
        $this->assertFalse($entry->fresh()->dueWasGuessed());
    }

    public function test_a_single_item_is_not_reported_as_items(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marcos Silva');

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $this->assertSame('agenda_do_dia_1_link', $request['template']['name']);
            $this->assertCount(2, $request['template']['components'][0]['parameters']);

            return true;
        });
    }

    /**
     * A long day is named down to three and counted in full. The count is what
     * keeps a busy morning from *looking* like a quiet one.
     */
    public function test_a_long_day_is_truncated_but_still_counted(): void
    {
        $seller = $this->pairedSeller();

        foreach (['Um', 'Dois', 'Três', 'Quatro', 'Cinco'] as $name) {
            $this->entry($seller, $name);
        }

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $parameters = array_column($request['template']['components'][0]['parameters'], 'text');

            $this->assertSame('agenda_do_dia_mais_link', $request['template']['name']);
            $this->assertCount(5, $parameters, 'the name, three entries and the rest');
            $this->assertSame('2 itens', $parameters[4]);

            return true;
        });
    }

    /**
     * Meta refuses a parameter value carrying a newline, a tab or more than
     * four consecutive spaces — hours later, in a queue, with a generic error.
     * A title is free text from the customer screen or from a transcript, so
     * this is not hypothetical.
     */
    public function test_the_parameter_carries_nothing_meta_refuses(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marcos Silva', ['title' => "Enviar\na proposta\tcom     desconto"]);

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $list = $request['template']['components'][0]['parameters'][1]['text'];

            $this->assertStringNotContainsString("\n", $list);
            $this->assertStringNotContainsString("\t", $list);
            $this->assertDoesNotMatchRegularExpression('/ {5}/', $list);

            return true;
        });
    }

    /**
     * Meta refuses a body parameter over 1024 characters, and
     * `SendWhatsAppTemplate::sanitize()` does not check length — so an
     * over-long list comes back from the Graph API as a generic error, hours
     * later, and costs that salesperson the whole digest.
     *
     * `agenda_entries.title` allows 255 and the conversation scan uses it: a
     * model asked for an imperative sentence writes one. Three of those beside
     * three customer names is how the limit is actually reached.
     */
    public function test_a_long_title_cannot_push_the_parameter_past_metas_limit(): void
    {
        $seller = $this->pairedSeller();

        // Both columns allow 255, and the worst case is three of each: without
        // the caps that is ~1500 characters in one parameter.
        foreach (['Um', 'Dois', 'Três'] as $name) {
            $this->entry($seller, mb_substr(str_repeat("Nome comprido {$name} ", 20), 0, 250), [
                'title' => mb_substr(str_repeat('enviar a proposta revisada com o desconto ', 8), 0, 250),
                'due_date' => now()->subDay()->toDateString(),
            ]);
        }

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $entries = array_slice(array_column($request['template']['components'][0]['parameters'], 'text'), 1);

            $this->assertCount(3, $entries);

            foreach ($entries as $entry) {
                $this->assertLessThan(1024, mb_strlen($entry));

                // The cut lands on the title, never on the marker: "(atrasada)"
                // is the word that decides whether somebody opens the app now.
                $this->assertStringEndsWith(', atrasada)', $entry);
            }

            return true;
        });
    }

    /**
     * The two kinds have different lower bounds, and it is the whole rule: an
     * unfinished task carries over because that is what a deadline is, while
     * yesterday's meeting is over whether or not anybody went.
     */
    public function test_yesterdays_event_is_gone_and_yesterdays_task_is_not(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Joana Prado', [
            'kind' => AgendaEntryKind::Event,
            'title' => 'Reunião de ontem',
            'due_date' => now()->subDay()->toDateString(),
        ]);
        $this->entry($seller, 'Marcos Silva', [
            'title' => 'Tarefa de ontem',
            'due_date' => now()->subDay()->toDateString(),
        ]);

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertSent(function ($request) {
            $parameters = array_column($request['template']['components'][0]['parameters'], 'text');

            $this->assertCount(2, $parameters);
            $this->assertStringContainsString('Tarefa de ontem', $parameters[1]);
            $this->assertStringNotContainsString('Reunião de ontem', implode(' ', $parameters));

            return true;
        });
    }

    /**
     * A digest saying "nothing to report" teaches people to ignore the channel,
     * and the channel's whole value is that it only speaks when it matters.
     */
    public function test_it_says_nothing_when_there_is_nothing_to_say(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marcos Silva', ['due_date' => now()->addWeek()->toDateString()]);
        $this->entry($seller, 'Joana Prado', ['title' => 'Já feita', 'done' => true]);

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_it_skips_a_salesperson_who_turned_notices_off(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marcos Silva');

        $seller->update(['whatsapp_notices' => false]);

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_it_skips_a_salesperson_who_never_paired(): void
    {
        $seller = $this->seller();
        $this->entry($seller, 'Marcos Silva');

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Http::assertNothingSent();
    }

    /**
     * `set_config` is session-scoped and does not roll back. A tenant left
     * behind would be inherited by the next salesperson in the loop — and they
     * belong to another company.
     */
    public function test_the_digest_leaves_no_tenant_behind(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marcos Silva');

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        $this->assertNull(Tenancy::current());
    }

    /**
     * Each salesperson must be read inside their own organization, never
     * through whatever tenant the previous iteration left set.
     */
    public function test_it_reads_each_salesperson_inside_their_own_organization(): void
    {
        $first = $this->pairedSeller('5520988880001', 'Ana Souza');
        $this->entry($first, 'Cliente da Ana');

        $second = $this->pairedSeller('5520970000002', 'Bruno Lima');
        $this->entry($second, 'Cliente do Bruno');

        Tenancy::forget();

        $this->artisan('assistant:daily-digest')->assertSuccessful();

        $byRecipient = [];

        Http::assertSent(function ($request) use (&$byRecipient) {
            $byRecipient[$request['to']] = array_column(
                $request['template']['components'][0]['parameters'], 'text',
            );

            return true;
        });

        $this->assertStringContainsString('Cliente da Ana', $byRecipient['5520988880001'][1]);
        $this->assertStringContainsString('Cliente do Bruno', $byRecipient['5520970000002'][1]);
    }

    public function test_the_dry_run_sends_nothing(): void
    {
        $seller = $this->pairedSeller();
        $this->entry($seller, 'Marcos Silva');

        Tenancy::forget();

        $this->artisan('assistant:daily-digest', ['--dry-run' => true])->assertSuccessful();

        Http::assertNothingSent();
    }

    // --------------------------------------------------------- failed message

    public function test_it_warns_the_salesperson_that_a_message_did_not_arrive(): void
    {
        $seller = $this->pairedSeller();
        $interaction = $this->failedInteraction($seller, 'Marcos Silva', 'A janela de 24 horas fechou');

        Tenancy::forget();

        (new NotifyFailedMessage($seller->organization_id, $interaction->id))->handle(app(NotifySeller::class));

        Http::assertSent(function ($request) {
            $this->assertSame('mensagem_nao_entregue_link', $request['template']['name']);

            $parameters = array_column($request['template']['components'][0]['parameters'], 'text');

            $this->assertSame(['Ana', 'Marcos Silva', 'A janela de 24 horas fechou'], $parameters);

            return true;
        });
    }

    /**
     * A burst of receipts failing at once is one problem, not twenty messages.
     */
    public function test_it_warns_at_most_once_an_hour(): void
    {
        $seller = $this->pairedSeller();
        $first = $this->failedInteraction($seller, 'Marcos Silva', 'Erro');
        $second = $this->failedInteraction($seller, 'Joana Prado', 'Erro');

        Tenancy::forget();

        foreach ([$first, $second] as $interaction) {
            (new NotifyFailedMessage($seller->organization_id, $interaction->id))
                ->handle(app(NotifySeller::class));
        }

        Http::assertSentCount(1);
    }

    /**
     * Receipts arrive out of order and Meta redelivers, so a `failed` seen at
     * webhook time can be stale by the time the worker runs. Telling somebody a
     * delivered message failed is worse than staying quiet.
     */
    public function test_it_stays_quiet_when_the_status_moved_on(): void
    {
        $seller = $this->pairedSeller();
        $interaction = $this->failedInteraction($seller, 'Marcos Silva', 'Erro');

        Tenancy::useId($seller->organization_id);
        $interaction->update(['metadata' => [
            ...$interaction->metadata,
            'wa_status' => MessageStatus::Delivered->value,
        ]]);

        Tenancy::forget();

        (new NotifyFailedMessage($seller->organization_id, $interaction->id))
            ->handle(app(NotifySeller::class));

        Http::assertNothingSent();
    }

    public function test_it_stops_quietly_when_the_interaction_is_gone(): void
    {
        $seller = $this->pairedSeller();

        Tenancy::forget();

        (new NotifyFailedMessage($seller->organization_id, 999_999))
            ->handle(app(NotifySeller::class));

        Http::assertNothingSent();
    }

    /**
     * The digest filters opted-out salespeople in its own query, so it never
     * reaches `NotifySeller`'s gate. This path does: the job resolves the user
     * from the interaction, with nothing between it and the send. Without the
     * gate, muting notices would silence the digest and leave delivery alerts
     * arriving anyway.
     */
    public function test_a_muted_salesperson_gets_no_delivery_alert(): void
    {
        $seller = $this->pairedSeller();
        $interaction = $this->failedInteraction($seller, 'Marcos Silva', 'Erro');

        Tenancy::useId($seller->organization_id);
        $seller->update(['whatsapp_notices' => false]);

        Tenancy::forget();

        (new NotifyFailedMessage($seller->organization_id, $interaction->id))
            ->handle(app(NotifySeller::class));

        Http::assertNothingSent();
    }

    /**
     * Same gate, the other half: a salesperson who never paired has no number
     * to send to, and `SendWhatsAppTemplate` would happily post an empty `to`
     * to the Graph API rather than notice.
     */
    public function test_an_unpaired_salesperson_gets_no_delivery_alert(): void
    {
        $seller = $this->seller();
        $interaction = $this->failedInteraction($seller, 'Marcos Silva', 'Erro');

        Tenancy::forget();

        (new NotifyFailedMessage($seller->organization_id, $interaction->id))
            ->handle(app(NotifySeller::class));

        Http::assertNothingSent();
    }

    public function test_the_job_leaves_no_tenant_behind(): void
    {
        $seller = $this->pairedSeller();
        $interaction = $this->failedInteraction($seller, 'Marcos Silva', 'Erro');

        Tenancy::forget();

        (new NotifyFailedMessage($seller->organization_id, $interaction->id))
            ->handle(app(NotifySeller::class));

        $this->assertNull(Tenancy::current());
    }

    /**
     * `wa_error` is Meta's text and lands in a template parameter — a line
     * break there is refused by the Graph API hours later, in a queue.
     */
    public function test_a_multiline_graph_error_does_not_break_the_send(): void
    {
        $seller = $this->pairedSeller();
        $interaction = $this->failedInteraction($seller, 'Marcos Silva', "Erro\nem duas linhas");

        Tenancy::forget();

        (new NotifyFailedMessage($seller->organization_id, $interaction->id))
            ->handle(app(NotifySeller::class));

        Http::assertSent(function ($request) {
            $reason = $request['template']['components'][0]['parameters'][2]['text'];

            $this->assertSame('Erro em duas linhas', $reason);

            return true;
        });
    }

    // ---------------------------------------------------------------- fixtures

    private function seller(string $name = 'Ana Souza'): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'name' => $name,
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function pairedSeller(string $number = '5520988880001', string $name = 'Ana Souza'): User
    {
        $user = $this->seller($name);

        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, $number);
        Tenancy::useId($user->organization_id);

        return $user->fresh();
    }

    /**
     * One customer with one agenda entry, due today unless told otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function entry(User $seller, string $customerName, array $attributes = []): AgendaEntry
    {
        Tenancy::useId($seller->organization_id);

        $customer = Customer::create([
            'name' => $customerName,
            'assigned_to' => $seller->id,
            'created_by' => $seller->id,
        ]);

        return $customer->agendaEntries()->create([
            'created_by' => $seller->id,
            'kind' => AgendaEntryKind::Task,
            'title' => 'Enviar a proposta',
            'due_date' => now()->toDateString(),
            'source' => AgendaEntrySource::Manual,
            ...$attributes,
        ]);
    }

    private function failedInteraction(User $seller, string $customerName, string $error): Interaction
    {
        Tenancy::useId($seller->organization_id);

        $customer = Customer::create([
            'name' => $customerName,
            'assigned_to' => $seller->id,
            'created_by' => $seller->id,
        ]);

        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'Segue a proposta',
            'occurred_at' => now(),
            'metadata' => [
                'direction' => 'out',
                'wa_message_id' => 'wamid.'.uniqid(),
                'wa_status' => MessageStatus::Failed->value,
                'wa_error' => $error,
            ],
        ]);
    }
}
