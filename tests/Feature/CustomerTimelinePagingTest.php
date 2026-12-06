<?php

namespace Tests\Feature;

use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\View\Components\Customers\Timeline;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The customer's history a page at a time, and narrowed by words and a period.
 *
 * The search is the part with a way to go wrong silently: a WhatsApp message's
 * words are its line owner's, and a row returned because its hidden text
 * matched would tell the searcher what that text says.
 */
class CustomerTimelinePagingTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $seller;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-04 15:00'));

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->actingAs($this->seller);

        $this->customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id,
            'assigned_to' => $this->seller->id,
            'created_by' => $this->seller->id,
            'name' => 'Joana',
        ]);
    }

    public function test_it_shows_the_newest_page_and_offers_more(): void
    {
        $this->history(25);

        $content = $this->page();

        $this->assertStringContainsString('Mensagem 25 ', $content);
        $this->assertStringContainsString('Mensagem 6 ', $content);
        $this->assertStringNotContainsString('Mensagem 5 ', $content);
        $this->assertStringContainsString('Ver mais', $content);
    }

    public function test_more_opens_one_page_further_and_stops_at_the_end(): void
    {
        $this->history(25);

        $content = $this->page(['shown' => 40]);

        $this->assertStringContainsString('Mensagem 1 ', $content);
        $this->assertStringNotContainsString('Ver mais', $content);
    }

    public function test_a_short_history_offers_nothing_more(): void
    {
        $this->history(Timeline::PAGE);

        $this->assertStringNotContainsString('Ver mais', $this->page());
    }

    public function test_what_was_opened_is_capped(): void
    {
        $this->assertSame(Timeline::MAX_SHOWN, $this->filters(['shown' => 999999])['shown']);
        $this->assertSame(Timeline::PAGE, $this->filters(['shown' => -3])['shown']);
        $this->assertSame(Timeline::PAGE, $this->filters(['shown' => 'tudo'])['shown']);
    }

    public function test_the_search_finds_words_regardless_of_accents(): void
    {
        $this->row('Mandei o orçamento revisado');
        $this->row('Bom dia!');

        $content = $this->page(['search' => 'ORCAMENTO']);

        $this->assertStringContainsString('Mandei o orçamento revisado', $content);
        $this->assertStringNotContainsString('Bom dia!', $content);
        $this->assertStringContainsString('Limpar busca', $content);

        $this->assertStringNotContainsString('Limpar busca', $this->page());
    }

    /**
     * The reason for `whereTextVisibleTo()`. The colleague's message is on the
     * page without a search, with its words withheld; with one, a match on
     * those words would be a way to read them.
     */
    public function test_the_search_never_matches_words_the_viewer_cannot_read(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $this->row('proposta fechada em 12 mil', user: $colleague);
        $this->row('proposta enviada', type: InteractionType::Note, user: $colleague);

        $this->assertStringNotContainsString('proposta fechada', $this->page());

        $content = $this->page(['search' => 'proposta']);
        $this->assertStringContainsString('proposta enviada', $content);
        $this->assertSame(1, preg_match_all('/id="interaction-\d+"/', $content));

        $this->assertStringContainsString('Nada encontrado com essa busca.', $this->page(['search' => '12 mil']));
    }

    public function test_the_period_includes_both_ends_to_the_minute(): void
    {
        // Markers no generated name can hold: a plain "antes" failed on CI the
        // day the factory named the seller Cervantes.
        $this->row('msg-antes-do-periodo', at: '2026-11-01 09:59');
        $this->row('msg-na-abertura', at: '2026-11-01 10:00');
        $this->row('msg-no-ultimo-minuto', at: '2026-11-02 18:30:45');
        $this->row('msg-depois-do-periodo', at: '2026-11-02 18:31');

        $content = $this->page(['from' => '2026-11-01T10:00', 'to' => '2026-11-02T18:30']);

        $this->assertStringContainsString('msg-na-abertura', $content);
        $this->assertStringContainsString('msg-no-ultimo-minuto', $content);
        $this->assertStringNotContainsString('msg-antes-do-periodo', $content);
        $this->assertStringNotContainsString('msg-depois-do-periodo', $content);
    }

    public function test_a_period_that_does_not_parse_is_ignored(): void
    {
        $this->row('Bom dia!');

        $this->get(route('customers.show', [$this->customer, 'filter' => ['from' => 'ontem', 'to' => ['x']]]))->customerPanel()
            ->assertOk()
            ->assertSee('Bom dia!');
    }

    public function test_the_filtered_history_comes_back_as_the_slot(): void
    {
        $this->row('Mandei o orçamento');
        $this->row('Bom dia!');

        $slot = $this->getJson(route('customers.show', [$this->customer, 'filter' => ['search' => 'orçamento']]))
            ->assertOk()
            ->json('updatableSlots.0');

        $this->assertSame(Timeline::SLOT_ID, $slot['id']);
        $this->assertStringContainsString('Mandei o orçamento', $slot['content']);
        $this->assertStringNotContainsString('Bom dia!', $slot['content']);
        $this->assertStringContainsString('value="orçamento"', $slot['content']);
    }

    // ------------------------------------------------- "ver no histórico"

    /** The message a link names is pages down: the list becomes a window around it. */
    public function test_a_message_pages_down_opens_a_window_around_it(): void
    {
        $this->history(60);
        $target = Interaction::where('content', 'Mensagem 30 ')->sole();

        $content = $this->page(['around' => $target->id]);

        $this->assertStringContainsString('Mensagem 34 ', $content);
        $this->assertStringNotContainsString('Mensagem 35 ', $content);
        $this->assertStringContainsString('Mensagem 22 ', $content);
        $this->assertStringNotContainsString('Mensagem 21 ', $content);
        $this->assertStringContainsString('Mostrando a conversa em torno de', $content);
        $this->assertStringContainsString('Ver mensagens mais recentes', $content);
        $this->assertStringContainsString('Ver mensagens anteriores', $content);
        $this->assertStringContainsString('Voltar ao histórico recente', $content);
        $this->assertStringNotContainsString('Ver mais', $content);
        $this->assertStringContainsString('id="interaction-'.$target->id.'" data-focus="true"', $content);
        $this->assertSame(1, substr_count($content, 'data-focus="true"'));

        // Newest first, like the list: the rows above the message are not drawn in reverse.
        $this->assertStringContainsString('Mensagem 34 ', $content);
        $this->assertSame(
            ['Mensagem 34 ', 'Mensagem 33 ', 'Mensagem 32 ', 'Mensagem 31 ', 'Mensagem 30 ', 'Mensagem 29 '],
            array_slice($this->order($content), 0, 6),
        );

        // A new search leaves the window: the filter form resets what named it.
        $this->assertStringContainsString('&quot;reset&quot;:[&quot;filter[shown]&quot;,&quot;filter[around]&quot;,&quot;filter[after]&quot;,&quot;filter[before]&quot;]', $content);
    }

    public function test_each_end_of_the_window_opens_on_its_own(): void
    {
        $this->history(60);
        $target = Interaction::where('content', 'Mensagem 30 ')->sole();

        $newer = $this->page(['around' => $target->id, 'after' => 4 + Timeline::PAGE]);
        $older = $this->page(['around' => $target->id, 'before' => 8 + Timeline::PAGE]);

        $this->assertStringContainsString('Mensagem 54 ', $newer);
        $this->assertStringNotContainsString('Mensagem 55 ', $newer);
        $this->assertStringNotContainsString('Mensagem 21 ', $newer);
        $this->assertStringContainsString('Mensagem 2 ', $older);
        $this->assertStringNotContainsString('Mensagem 35 ', $older);
    }

    public function test_an_end_with_nothing_beyond_offers_no_button(): void
    {
        $this->history(60);
        $oldest = Interaction::where('content', 'Mensagem 3 ')->sole();

        $content = $this->page(['around' => $oldest->id]);

        $this->assertStringContainsString('Mensagem 1 ', $content);
        $this->assertStringNotContainsString('Ver mensagens anteriores', $content);
        $this->assertStringContainsString('Ver mensagens mais recentes', $content);
    }

    /** Near the top the normal list already holds it: no window, but it is marked. */
    public function test_a_message_on_the_newest_page_keeps_the_normal_list_and_is_marked(): void
    {
        $this->history(60);
        $target = Interaction::where('content', 'Mensagem 50 ')->sole();

        $content = $this->page(['around' => $target->id]);

        $this->assertStringNotContainsString('Mostrando a conversa em torno de', $content);
        $this->assertStringContainsString('Mensagem 60 ', $content);
        $this->assertStringContainsString('Ver mais', $content);
        $this->assertStringContainsString('id="interaction-'.$target->id.'" data-focus="true"', $content);
    }

    public function test_a_message_that_is_not_this_customers_is_ignored(): void
    {
        $this->history(30);
        $other = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id, 'assigned_to' => $this->seller->id,
            'created_by' => $this->seller->id, 'name' => 'Outra',
        ]);
        $stranger = Interaction::withoutGlobalScopes()->create([
            'organization_id' => $other->organization_id, 'customer_id' => $other->id, 'user_id' => $this->seller->id,
            'type' => InteractionType::WhatsApp, 'content' => 'Segredo de outra', 'occurred_at' => now()->subDays(5),
            'metadata' => ['direction' => 'in'],
        ]);

        $content = $this->page(['around' => $stranger->id]);

        $this->assertStringNotContainsString('Segredo de outra', $content);
        $this->assertStringNotContainsString('Mostrando a conversa em torno de', $content);
        $this->assertStringContainsString('Mensagem 30 ', $content);
        $this->assertSame(0, substr_count($content, 'data-focus="true"'));
    }

    /** The message need not match what was typed in the search before the link was followed. */
    public function test_a_named_message_wins_over_a_search_that_would_hide_it(): void
    {
        $this->history(60);
        $target = Interaction::where('content', 'Mensagem 30 ')->sole();

        $content = $this->page(['around' => $target->id, 'search' => 'nada disso']);

        $this->assertStringContainsString('Mensagem 30 ', $content);
        $this->assertStringNotContainsString('Nada encontrado', $content);
    }

    /** The same on the newest page, where the list is not a window and the search would still narrow it. */
    public function test_a_named_message_on_the_newest_page_wins_over_a_search_too(): void
    {
        $this->history(30);
        $target = Interaction::where('content', 'Mensagem 28 ')->sole();

        $content = $this->page(['around' => $target->id, 'search' => 'nada disso']);

        $this->assertStringContainsString('Mensagem 28 ', $content);
        $this->assertStringNotContainsString('Nada encontrado', $content);
        $this->assertStringNotContainsString('value="nada disso"', $content);
    }

    /** Rows of the same minute are ordered by id, so the window cannot skip or repeat one. */
    public function test_rows_at_the_same_moment_keep_their_order_in_the_window(): void
    {
        $at = now()->subDay()->toDateTimeString();
        foreach (range(1, 30) as $n) {
            $this->row("Mensagem {$n} ", at: $at);
        }
        $target = Interaction::where('content', 'Mensagem 5 ')->sole();

        $content = $this->page(['around' => $target->id]);

        foreach (range(1, 9) as $n) {
            $this->assertStringContainsString("Mensagem {$n} ", $content);
        }
        $this->assertStringNotContainsString('Mensagem 10 ', $content);
        $this->assertSame(9, substr_count($content, 'data-focus='));
    }

    public function test_the_window_comes_back_as_the_slot(): void
    {
        $this->history(60);
        $target = Interaction::where('content', 'Mensagem 30 ')->sole();

        $slot = $this->getJson(route('customers.show', [$this->customer, 'filter' => ['around' => $target->id]]))
            ->assertOk()
            ->json('updatableSlots.0');

        $this->assertSame(Timeline::SLOT_ID, $slot['id']);
        $this->assertStringContainsString('Mostrando a conversa em torno de', $slot['content']);
    }

    public function test_the_link_names_the_message_and_keeps_the_anchor(): void
    {
        $url = Timeline::historyUrl($this->customer, 77);

        $this->assertStringContainsString('filter%5Baround%5D=77', $url);
        $this->assertStringEndsWith('#interaction-77', $url);
    }

    /** @return array<int, string> the "Mensagem N " labels, in the order the page draws them */
    private function order(string $content): array
    {
        preg_match_all('/Mensagem \d+ /', $content, $found);

        return $found[0];
    }

    private function page(array $filter = []): string
    {
        return $this->get(route('customers.show', [$this->customer, 'filter' => $filter]))->customerPanel()->assertOk()->getContent();
    }

    private function filters(array $filter): array
    {
        request()->merge(['filter' => $filter]);

        return Timeline::requestedFilters();
    }

    /** Numbered oldest first, a minute apart, with a trailing space so "1 " is not "10". */
    private function history(int $count): void
    {
        foreach (range(1, $count) as $n) {
            $this->row("Mensagem {$n} ", at: now()->subMinutes($count - $n)->toDateTimeString());
        }
    }

    private function row(string $content, ?string $at = null, InteractionType $type = InteractionType::WhatsApp, ?User $user = null): Interaction
    {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $this->customer->organization_id,
            'customer_id' => $this->customer->id,
            'user_id' => ($user ?? $this->seller)->id,
            'type' => $type,
            'content' => $content,
            'occurred_at' => $at ?? now(),
            'metadata' => $type === InteractionType::WhatsApp ? ['direction' => 'in'] : ['source' => Interaction::SOURCE_MANUAL],
        ]);
    }
}
