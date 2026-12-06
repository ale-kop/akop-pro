<?php

namespace Tests\Feature;

use App\Actions\Agenda\RecordPendingRequests;
use App\Ai\TunedAgent;
use App\Enums\CustomerKind;
use App\Enums\HighlightKind;
use App\Enums\InteractionType;
use App\Jobs\DetectPendingRequests;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Customers\Dossier;
use App\Services\PendingRequestService;
use App\Support\Digest\ScanTallies;
use App\Support\Tenancy;
use App\View\Components\Customers\Timeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Destaques" — what stood out in a conversation, read by the conversation scan
 * in the same model call that finds tasks and promises.
 *
 * Most of these are about refusing: a highlight the customer never gave is the
 * failure that matters, because the salesperson is the one who brings it up.
 * So the scan's own claims are checked against the message they point at, and
 * the tests below feed it claims that should not survive.
 */
class ConversationHighlightsTest extends TestCase
{
    use RefreshesTenantDatabase;

    /** A Thursday. */
    private const TODAY = '2026-11-05 14:30:00';

    private User $seller;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY));

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create(), 'name' => 'Ana Souza']);
        $this->customer = $this->customer('Juliana Prado');
    }

    // ------------------------------------------------------------ extraction

    public function test_an_objection_the_customer_voiced_is_written_with_its_message(): void
    {
        $said = $this->inbound('Recebi outra proposta com 10% de desconto, vou comparar e te falo.', now()->subHours(3));
        $this->outbound('Entendi, me avisa!', now()->subHours(2));

        $this->scan([$this->highlight('objection', 'Concorrente ofereceu 10% de desconto', 'recebi outra proposta com 10% de desconto')]);

        $highlight = $this->sole();
        $this->assertSame(HighlightKind::Objection, $highlight->kind);
        $this->assertSame('Concorrente ofereceu 10% de desconto', $highlight->text);
        $this->assertSame($said->id, $highlight->interaction_id);
    }

    /**
     * The guard against an invented highlight: the words have to be in the
     * message they claim to come from.
     */
    public function test_a_quote_that_is_not_in_the_message_is_refused(): void
    {
        $this->inbound('Vou ver com o pessoal aqui e te falo.', now()->subHours(3));

        $this->scan([$this->highlight('objection', 'Achou caro', 'achei caro')]);

        $this->assertNone();
    }

    /**
     * A refused quote raises nothing, so each scan adds to `scan_tallies` how
     * much of the model's answer survived — the one place a model that
     * paraphrases more shows up, read by the weekly digest. Counts only: the
     * customer's words never reach the table.
     */
    public function test_each_scan_tallies_how_much_of_the_answer_was_kept_and_no_words(): void
    {
        config(['services.pending_request.model' => 'claude-haiku-5-5', 'services.pending_request.effort' => 'low']);

        $this->inbound('Recebi outra proposta com 10% de desconto, vou comparar e te falo.', now()->subHours(3));

        $this->scan([
            $this->highlight('objection', 'Concorrente ofereceu 10% de desconto', 'recebi outra proposta com 10% de desconto'),
            $this->highlight('objection', 'Achou caro', 'o preço está acima do que eu esperava'),
        ]);

        $row = (array) DB::table('scan_tallies')->sole();

        $this->assertSame('2026-11-05', substr((string) $row['day'], 0, 10));
        $this->assertSame(['claude-haiku-5-5', 'low', 1, 1], [$row['model'], $row['effort'], $row['scans'], $row['customer_scans']]);
        $this->assertSame([2, 1], [$row['highlights_proposed'], $row['highlights_kept']]);
        $this->assertSame([0, 0], [$row['pending_proposed'], $row['pending_kept']]);
        $this->assertStringNotContainsString('desconto', json_encode($row));
    }

    /**
     * One row per day and setting: a second scan adds to it, and a change of
     * effort starts a row of its own instead of averaging the two — which is
     * what lets the digest show `low` and `medium` side by side the week the
     * owner moves it.
     */
    public function test_scans_accumulate_per_day_and_split_by_effort(): void
    {
        config(['services.pending_request.model' => 'claude-haiku-5-5', 'services.pending_request.effort' => 'low']);

        $this->inbound('Recebi outra proposta com 10% de desconto, vou comparar e te falo.', now()->subHours(3));
        $this->scan([$this->highlight('objection', 'Concorrente ofereceu 10% de desconto', 'recebi outra proposta com 10% de desconto')]);

        $this->inbound('Quem decide é a diretoria, semana que vem.', now()->subHours(2));
        $this->scan([$this->highlight('decision_maker', 'A diretoria decide', 'Quem decide é a diretoria', message: 2)]);

        config(['services.pending_request.effort' => null]);
        $this->inbound('O prazo de entrega de vocês é longo demais.', now()->subHour());
        $this->scan([$this->highlight('objection', 'Achou o prazo longo', 'prazo inventado pelo modelo')]);

        $rows = DB::table('scan_tallies')->orderBy('effort')->get(['effort', 'scans', 'highlights_proposed', 'highlights_kept'])
            ->map(fn ($row) => (array) $row)->all();

        $this->assertSame([
            ['effort' => '', 'scans' => 1, 'highlights_proposed' => 1, 'highlights_kept' => 0],
            ['effort' => 'low', 'scans' => 2, 'highlights_proposed' => 2, 'highlights_kept' => 2],
        ], $rows);
    }

    /**
     * A colleague thread is a scan but has no highlights to give, so it must
     * not count against the highlights ratio as a scan that kept nothing.
     */
    public function test_a_colleague_scan_counts_as_a_scan_and_adds_no_highlight_figures(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);

        Tenancy::useId($this->seller->organization_id);
        $this->customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id,
            'kind' => CustomerKind::Colleague,
            'assigned_to' => $this->seller->id,
            'colleague_user_id' => $colleague->id,
            'name' => $colleague->name,
        ]);

        $this->inbound('Achei caro esse fornecedor.', now()->subHours(3));
        $this->scan([$this->highlight('objection', 'Achou caro', 'Achei caro')]);

        $row = DB::table('scan_tallies')->sole();

        $this->assertSame([1, 0, 0], [$row->scans, $row->customer_scans, $row->highlights_proposed]);
    }

    /**
     * The count is a report about the scan; losing one costs a row of a
     * weekly e-mail, never the reading a salesperson is waiting on.
     */
    public function test_a_failing_tally_does_not_fail_the_scan(): void
    {
        Exceptions::fake();

        $this->app->instance(ScanTallies::class, new class extends ScanTallies
        {
            public function record(string $model, ?string $effort, array $counts): void
            {
                throw new RuntimeException('tally down');
            }
        });

        $this->inbound('Recebi outra proposta com 10% de desconto, vou comparar e te falo.', now()->subHours(3));
        $this->scan([$this->highlight('objection', 'Concorrente ofereceu 10% de desconto', 'recebi outra proposta com 10% de desconto')]);

        $this->assertSame('Concorrente ofereceu 10% de desconto', $this->sole()->text);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'tally down');
    }

    public function test_the_salespersons_own_message_is_never_where_the_customer_stands(): void
    {
        $this->inbound('Oi, tudo bem?', now()->subHours(4));
        $this->outbound('O preço está acima do que vocês pagam hoje, eu sei.', now()->subHours(3));

        $this->scan([$this->highlight('objection', 'Preço acima do atual', 'O preço está acima do que vocês pagam hoje', message: 2)]);

        $this->assertNone();
    }

    /**
     * The owner's decision (2026-11-05): who decides may come from the
     * salesperson's own note of a call — and only that kind may.
     */
    public function test_a_call_note_may_say_who_decides_and_nothing_else(): void
    {
        $this->inbound('Me liga amanhã?', now()->subHours(4));
        $this->note('Liguei. Quem assina é o sócio, Rogério. Achou o prazo longo.', now()->subHours(3));

        $this->scan([
            $this->highlight('decision_maker', 'Quem assina é o sócio, Rogério', 'Quem assina é o sócio, Rogério', message: 2),
            $this->highlight('objection', 'Achou o prazo longo', 'Achou o prazo longo', message: 2),
        ]);

        $this->assertSame([HighlightKind::DecisionMaker], ConversationHighlight::all()->pluck('kind')->all());
    }

    /**
     * "O que quer" and "Alçada / restrição" were retired on 2026-11-07: of the
     * 40 on record, 4 were right (docs-and-specs/customer-ficha.md, "The
     * audit"). A model that still answers with one — the customer's own words,
     * quoted exactly — writes nothing.
     */
    public function test_the_retired_standing_facts_are_never_written(): void
    {
        $this->inbound('Preciso que não pare a operação. Eu aprovo sozinho até 50 mil.', now()->subHours(3));

        $this->scan([
            $this->highlight('want', 'Não pode parar a operação', 'Preciso que não pare a operação'),
            $this->highlight('constraint', 'Aprova sozinho até R$ 50 mil', 'Eu aprovo sozinho até 50 mil'),
        ]);

        $this->assertNone();
    }

    public function test_a_kind_outside_the_list_is_refused(): void
    {
        $this->inbound('Adorei a apresentação de vocês!', now()->subHours(3));

        $this->scan([$this->highlight('sentiment', 'Gostou da apresentação', 'Adorei a apresentação')]);

        $this->assertNone();
    }

    /**
     * The day comes from PHP, never from the model.
     */
    public function test_a_deadline_the_customer_named_becomes_the_day_the_highlight_holds_until(): void
    {
        $this->inbound('Preciso receber antes do dia 20, senão não adianta.', now()->subHours(3));

        $this->scan([$this->highlight('timing', 'Precisa receber antes do dia 20', 'Preciso receber antes do dia 20', deadline: 'antes do dia 20')]);

        $this->assertSame('2026-11-20', $this->sole()->due_on->toDateString());
    }

    /**
     * The scan re-reads the tail of the conversation on every pass, so the same
     * sentence comes back — and one somebody rejected must stay rejected.
     */
    public function test_the_same_sentence_is_written_once_even_after_it_was_rejected(): void
    {
        $this->inbound('Achei caro, sinceramente.', now()->subHours(5));

        $objection = $this->highlight('objection', 'Achou caro', 'Achei caro');
        $this->scan([$objection]);
        $this->sole()->delete();

        $this->inbound('Mas me manda de novo a proposta?', now()->subHours(2));
        $this->scan([$objection]);

        $this->assertNone();
        $this->assertSame(1, ConversationHighlight::withTrashed()->count());
    }

    public function test_a_later_message_can_say_an_earlier_one_no_longer_holds(): void
    {
        $this->inbound('Achei caro, sinceramente.', now()->subHours(5));
        $this->scan([$this->highlight('objection', 'Achou caro', 'Achei caro')]);

        $settled = $this->inbound('Ok, nesse valor com o desconto a gente fecha.', now()->subHours(2));
        $this->scan([], resolved: [['highlight' => 'D1', 'message' => 2]]);

        $this->assertNotNull($this->sole()->resolved_at);
        $this->assertSame($settled->id, $this->sole()->resolved_by_interaction_id);
        $this->assertSame(0, ConversationHighlight::query()->current()->count());
    }

    /**
     * A wrong "resolved" takes a true fact off the screen, so it needs its
     * evidence: a newer message, from the customer or a call note. A bare
     * label, the salesperson's own reassurance, or the very message the
     * highlight came from resolve nothing.
     */
    public function test_resolving_needs_a_newer_message_from_the_customer(): void
    {
        $this->inbound('Achei caro, sinceramente.', now()->subHours(5));
        $this->scan([$this->highlight('objection', 'Achou caro', 'Achei caro')]);

        $this->outbound('Mas o preço está ótimo, comparado com o mercado!', now()->subHours(2));

        $this->scan([], resolved: [
            'D1',
            ['highlight' => 'D1', 'message' => 2],
            ['highlight' => 'D1', 'message' => 1],
            ['highlight' => 'D9', 'message' => 1],
        ]);

        $this->assertNull($this->sole()->resolved_at);
    }

    /**
     * A substring is not a quote: a fragment of a longer sentence, or one with
     * a "não" against it, says something other than what it is filed as.
     */
    public function test_a_quote_cut_from_a_negation_or_a_longer_sentence_is_refused(): void
    {
        $this->inbound('Achei caro não, tá ótimo.', now()->subHours(5));
        $this->inbound('Não achei caro.', now()->subHours(4));
        $this->inbound('ok obrigado', now()->subHours(3));

        $this->scan([
            $this->highlight('objection', 'Achou caro', 'achei caro', message: 1),
            $this->highlight('objection', 'Achou caro', 'achei caro', message: 2),
            $this->highlight('buying_signal', 'Aceitou', 'ok', message: 3),
        ]);

        $this->assertNone();
    }

    /**
     * "Até segunda" said last Friday is last Monday's deadline, not next
     * Monday's — the day is counted from when it was said, not when it was read.
     */
    public function test_a_deadline_is_counted_from_the_day_it_was_said(): void
    {
        // Inside the scan's week: a Friday, six days ago.
        $this->inbound('Preciso disso até segunda, sem falta.', Carbon::parse('2026-10-30 10:00:00'));

        $this->scan([$this->highlight('timing', 'Precisa até segunda', 'Preciso disso até segunda', deadline: 'até segunda')]);

        // The Monday after it was said, not the Monday after today (09/11).
        $this->assertSame('2026-11-02', $this->sole()->due_on->toDateString());
    }

    /**
     * The colleague variant cuts the highlights section out of the prompt, at
     * the real "## Fields" — not at the highlights' own fields heading.
     */
    /** The retired kinds are not asked for: a prompt that offers them is how they come back. */
    public function test_the_prompt_asks_for_the_four_kinds_only(): void
    {
        $method = new \ReflectionMethod(PendingRequestService::class, 'instructions');
        $instructions = $method->invoke(app(PendingRequestService::class), $this->customer);

        $this->assertStringContainsString('exactly these four', $instructions);
        $this->assertStringNotContainsString('"want"', $instructions);
        $this->assertStringNotContainsString('"constraint"', $instructions);
    }

    public function test_the_colleague_prompt_carries_no_highlights_section(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);

        Tenancy::useId($this->seller->organization_id);
        $thread = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id,
            'kind' => CustomerKind::Colleague,
            'assigned_to' => $this->seller->id,
            'colleague_user_id' => $colleague->id,
            'name' => $colleague->name,
        ]);

        $method = new \ReflectionMethod(PendingRequestService::class, 'instructions');
        $instructions = $method->invoke(app(PendingRequestService::class), $thread);

        $this->assertSame(1, substr_count($instructions, "\n## Fields\n"));
        $this->assertStringNotContainsString('## What stood out', $instructions);
        $this->assertStringNotContainsString('### Highlight fields', $instructions);
        $this->assertStringNotContainsString('Já destacado', $instructions);
        $this->assertStringContainsString('## This conversation is between two colleagues', $instructions);
    }

    public function test_a_colleague_thread_never_gets_one(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);

        Tenancy::useId($this->seller->organization_id);
        $this->customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id,
            'kind' => CustomerKind::Colleague,
            'assigned_to' => $this->seller->id,
            'colleague_user_id' => $colleague->id,
            'name' => $colleague->name,
        ]);

        $this->inbound('Achei caro esse fornecedor.', now()->subHours(3));
        $this->scan([$this->highlight('objection', 'Achou caro', 'Achei caro')]);

        $this->assertNone();
    }

    // ------------------------------------------------------------ what stays current

    /**
     * The fortnight is counted back from the customer's last message, so what
     * they said before going quiet stays in view through the silence — which
     * is when the home asks about them.
     */
    public function test_an_objection_stays_current_through_the_silence_after_it(): void
    {
        $old = $this->inbound('Achei caro. Quem decide é a diretoria.', now()->subDays(20));
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $old);

        $this->assertSame(1, ConversationHighlight::query()->current()->count());
    }

    public function test_an_objection_stops_being_current_a_fortnight_before_the_customers_last_word(): void
    {
        $old = $this->inbound('Achei caro. Quem decide é a diretoria.', now()->subDays(20));
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $old);
        $this->write(HighlightKind::DecisionMaker, 'Quem decide é a diretoria', 'Quem decide é a diretoria', $old);

        $this->inbound('Oi, voltei a pensar nisso.', now()->subDays(2));

        $this->assertSame([HighlightKind::DecisionMaker], ConversationHighlight::query()->current()->get()->pluck('kind')->all());
    }

    /**
     * Whoever never writes again does not keep their objections forever.
     */
    public function test_nothing_undated_outlives_the_ceiling(): void
    {
        $old = $this->inbound('Achei caro, sinceramente.', now()->subDays(ConversationHighlight::CEILING_DAYS + 1));
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $old);

        $this->assertSame(0, ConversationHighlight::query()->current()->count());
    }

    /**
     * Whatever the page shows, a later message can resolve: the scan is shown
     * the same newest few of each kind, so a run of objections does not push
     * "Decisão" out of its reach.
     */
    public function test_the_scan_is_shown_every_kind_however_many_objections_came_after(): void
    {
        $signer = $this->inbound('Quem assina é o Rogério, nosso diretor.', now()->subDays(10));
        $this->write(HighlightKind::DecisionMaker, 'O diretor Rogério assina', 'Quem assina é o Rogério', $signer);

        foreach (range(1, 9) as $n) {
            $said = $this->inbound("Achei caro o item {$n}.", now()->subDays(9)->addHours($n));
            $this->write(HighlightKind::Objection, "Objeção {$n}", "Achei caro o item {$n}", $said);
        }

        $this->inbound('E aí, alguma novidade?', now()->subHours(2));
        $this->scan([]);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '(decision_maker) O diretor Rogério assina')
            && str_contains($prompt->prompt, 'Objeção 9')
            && ! str_contains($prompt->prompt, 'Objeção 5'));
    }

    public function test_a_deadline_is_current_until_a_week_past_its_day(): void
    {
        $said = $this->inbound('Preciso até o dia 10.', now()->subDays(2));
        $this->write(HighlightKind::Timing, 'Precisa até o dia 10', 'Preciso até o dia 10', $said, dueOn: '2026-11-10');

        $this->travelTo('2026-11-17 09:00:00');
        $this->assertSame(1, ConversationHighlight::query()->current()->count());

        $this->travelTo('2026-11-18 09:00:00');
        $this->assertSame(0, ConversationHighlight::query()->current()->count());
    }

    // ------------------------------------------------------------ screens

    public function test_the_customer_page_shows_them_and_no_longer_lists_objections(): void
    {
        $said = $this->inbound('Recebi outra proposta com 10% de desconto.', now()->subDay());
        $this->write(HighlightKind::Objection, 'Concorrente ofereceu 10% de desconto', 'Recebi outra proposta com 10% de desconto', $said);

        $this->actingAs($this->seller)
            ->get(route('customers.show', $this->customer))->customerPanel()
            ->assertOk()
            ->assertSee('Destaques')
            ->assertSeeInOrder(['Atenção', 'Concorrente ofereceu 10% de desconto', '“Recebi outra proposta com 10% de desconto”', 'ver no histórico', 'Não é isso'])
            ->assertDontSee('Objeções')
            // The link names the message, so it can be reached when it is pages down.
            ->assertSee(Timeline::historyUrl($this->customer, $said->id), false)
            ->assertSee('data-ak-history-link="interaction-'.$said->id.'"', false);
    }

    /**
     * The line is the model's and goes wherever the customer does; the exact
     * words are the message's, and those are its line owner's.
     */
    public function test_the_exact_words_show_only_to_whoever_may_read_the_message(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $said = $this->inbound('Quem assina é o meu sócio.', now()->subDay(), lineOwner: $colleague);
        $this->write(HighlightKind::DecisionMaker, 'Quem assina é o sócio', 'Quem assina é o meu sócio', $said);

        $this->actingAs($this->seller)
            ->get(route('customers.show', $this->customer))->customerPanel()
            ->assertSee('Quem assina é o sócio')
            ->assertDontSee('“Quem assina é o meu sócio”', false);
    }

    /**
     * An edit or an "apagar para todos" took the words back.
     */
    public function test_the_exact_words_stop_showing_once_the_message_no_longer_says_them(): void
    {
        $said = $this->inbound('Achei caro demais.', now()->subDay());
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro demais', $said);

        $said->update(['content' => 'Esta mensagem foi apagada']);

        $this->actingAs($this->seller)
            ->get(route('customers.show', $this->customer))->customerPanel()
            ->assertSee('Achou caro')
            ->assertDontSee('“Achei caro demais”', false);
    }

    public function test_not_this_one_puts_it_away_and_remembers_who_said_so(): void
    {
        $said = $this->inbound('Achei caro.', now()->subDay());
        $highlight = $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $said);

        $this->actingAs($this->seller)
            ->deleteJson(route('customers.highlights.destroy', [$this->customer, $highlight]))
            ->assertOk()
            ->assertJsonPath('updatableSlots.0.id', 'customer-highlights-slot');

        $this->assertSoftDeleted($highlight);
        $this->assertSame($this->seller->id, ConversationHighlight::withTrashed()->find($highlight->id)->deleted_by);
    }

    public function test_a_highlight_of_another_customer_is_not_found(): void
    {
        $said = $this->inbound('Achei caro.', now()->subDay());
        $highlight = $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $said);
        $other = $this->customer('Outra Pessoa');

        $this->actingAs($this->seller)
            ->deleteJson(route('customers.highlights.destroy', [$other, $highlight]))
            ->assertNotFound();

        $this->assertNotSoftDeleted($highlight);
    }

    public function test_the_home_shows_the_newest_of_each_kind_per_customer(): void
    {
        $first = $this->inbound('Achei caro.', now()->subDays(3));
        $second = $this->inbound('Recebi outra proposta mais barata.', now()->subDay());
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $first);
        $this->write(HighlightKind::Objection, 'Tem proposta mais barata', 'Recebi outra proposta mais barata', $second);

        $this->actingAs($this->seller)
            ->get(route('profile.show', $this->seller))
            ->assertSee('Destaques das conversas')
            ->assertSee('Tem proposta mais barata')
            ->assertDontSee('Achou caro');
    }

    /** A standing fact that predates the retirement reaches neither the home nor a prompt. */
    public function test_a_standing_fact_from_before_reaches_neither_the_home_nor_a_prompt(): void
    {
        $said = $this->inbound('Preciso que não pare a operação. Achei caro.', now()->subDay());
        $this->write(HighlightKind::Want, 'Não pode parar a operação', 'Preciso que não pare a operação', $said);
        $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $said);

        $home = $this->actingAs($this->seller)->get(route('profile.show', $this->seller))->getContent();
        $list = substr($home, strpos($home, 'Destaques das conversas'), 3000);
        $this->assertStringContainsString('Achou caro', $list);
        $this->assertStringNotContainsString('Não pode parar a operação', $list);

        $prompt = app(Dossier::class)->for($this->customer->fresh(), refresh: false);
        $this->assertStringContainsString('Achou caro', $prompt);
        $this->assertStringNotContainsString('Não pode parar a operação', $prompt);
    }

    /**
     * The migration that took them off the page: every automatic one goes,
     * hard-deleted so it cannot read as refused; the ones somebody refused
     * stay, and so does every other kind.
     */
    public function test_the_migration_deletes_the_automatic_standing_facts_and_keeps_the_refused(): void
    {
        $said = $this->inbound('Preciso que não pare a operação. Eu aprovo até 50 mil. Achei caro.', now()->subDay());
        $want = $this->write(HighlightKind::Want, 'Não pode parar a operação', 'Preciso que não pare a operação', $said);
        $limit = $this->write(HighlightKind::Constraint, 'Aprova até R$ 50 mil', 'Eu aprovo até 50 mil', $said);
        $objection = $this->write(HighlightKind::Objection, 'Achou caro', 'Achei caro', $said);
        $other = $this->inbound('Quero algo simples.', now()->subHours(5));
        $refused = $this->write(HighlightKind::Want, 'Quer algo simples', 'Quero algo simples', $other);
        $refused->delete();

        // Inside the tenant: deployed, it runs on the owner connection, which
        // the policy does not filter; here the rows live in this test's
        // transaction on the application connection, so the criterion is what
        // is tested, and the reach is every migration's.
        (require database_path('migrations/2026_11_07_212443_delete_automatic_standing_facts.php'))->up();

        $this->assertNull(ConversationHighlight::withTrashed()->find($want->id));
        $this->assertNull(ConversationHighlight::withTrashed()->find($limit->id));
        $this->assertModelExists($objection);
        $this->assertSoftDeleted($refused);
    }

    public function test_the_question_on_the_home_carries_what_stood_out(): void
    {
        $deal = Deal::start($this->customer, ['user_id' => $this->seller->id, 'title' => 'Reforma', 'opened_at' => now()->subDays(20)]);
        $deal->forceFill(['stage_entered_at' => now()->subDays(20)])->save();
        $said = $this->inbound('Quem decide é a diretoria.', now()->subDay());
        $this->write(HighlightKind::DecisionMaker, 'Quem decide é a diretoria', 'Quem decide é a diretoria', $said);

        $content = $this->actingAs($this->seller)->get(route('profile.show', $this->seller))->getContent();

        $card = substr($content, strpos($content, 'data-queue-card'), 4000);
        $this->assertStringContainsString('Decisão', $card);
        $this->assertStringContainsString('Quem decide é a diretoria', $card);
    }

    // ------------------------------------------------------------ helpers

    /**
     * Runs the conversation scan the way a worker would — no tenant entered —
     * with the model answering `$highlights` and nothing else.
     *
     * @param  array<int, array<string, mixed>>  $highlights
     * @param  array<int, string>  $resolved
     */
    private function scan(array $highlights, array $resolved = []): void
    {
        TunedAgent::fake([json_encode([
            'pending' => [],
            'promises' => [],
            'deal' => null,
            'highlights' => $highlights,
            'resolved' => $resolved,
        ])]);

        Tenancy::forget();

        (new DetectPendingRequests($this->seller->organization_id, $this->customer->id))
            ->handle(app(RecordPendingRequests::class));

        Tenancy::useId($this->seller->organization_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function highlight(string $kind, string $text, string $quote, int $message = 1, ?string $deadline = null): array
    {
        return compact('kind', 'text', 'quote', 'message', 'deadline');
    }

    private function write(HighlightKind $kind, string $text, string $quote, Interaction $said, ?string $dueOn = null): ConversationHighlight
    {
        Tenancy::useId($this->seller->organization_id);

        return ConversationHighlight::create([
            'customer_id' => $said->customer_id,
            'interaction_id' => $said->id,
            'kind' => $kind,
            'text' => $text,
            'quote' => $quote,
            'due_on' => $dueOn,
        ]);
    }

    private function sole(): ConversationHighlight
    {
        Tenancy::useId($this->seller->organization_id);

        return ConversationHighlight::sole();
    }

    private function assertNone(): void
    {
        Tenancy::useId($this->seller->organization_id);

        $this->assertSame(0, ConversationHighlight::count());
    }

    private function customer(string $name): Customer
    {
        Tenancy::useId($this->seller->organization_id);

        return Customer::create(['name' => $name, 'assigned_to' => $this->seller->id, 'created_by' => $this->seller->id]);
    }

    private function inbound(string $content, Carbon $at, ?User $lineOwner = null): Interaction
    {
        return $this->message($content, $at, ['direction' => 'in', 'wa_message_id' => 'wamid.'.uniqid()], $lineOwner);
    }

    private function outbound(string $content, Carbon $at): Interaction
    {
        return $this->message($content, $at, ['direction' => 'out', 'wa_message_id' => 'wamid.'.uniqid()]);
    }

    /** A call the salesperson wrote down: no direction, which the scan labels "registro". */
    private function note(string $content, Carbon $at): Interaction
    {
        return $this->message($content, $at, ['source' => Interaction::SOURCE_MANUAL], type: InteractionType::Call);
    }

    private function message(string $content, Carbon $at, array $metadata, ?User $lineOwner = null, InteractionType $type = InteractionType::WhatsApp): Interaction
    {
        Tenancy::useId($this->seller->organization_id);

        return Interaction::create([
            'customer_id' => $this->customer->id,
            'user_id' => ($lineOwner ?? $this->seller)->id,
            'type' => $type,
            'content' => $content,
            'occurred_at' => $at,
            'metadata' => $metadata,
        ]);
    }
}
