<?php

namespace Tests\Feature;

use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\InteractionType;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The week as a board.
 *
 * Frozen to a Thursday throughout: a calendar tested on the real clock passes
 * every day except the ones where "this week" straddles a month or a year.
 */
class CalendarTest extends TestCase
{
    use RefreshesTenantDatabase;

    /** Thursday. The week runs Mon 31/08 → Sun 06/09. */
    private const TODAY = '2026-09-03 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY));
    }

    public function test_it_opens_on_the_current_week_with_seven_columns(): void
    {
        $this->signIn();

        $html = $this->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertStringContainsString('31 de agosto – 6 de setembro de 2026', $html);

        foreach (['seg', 'ter', 'qua', 'qui', 'sex', 'sáb', 'dom'] as $weekday) {
            $this->assertStringContainsString(">{$weekday}</span>", $html);
        }

        // Monday is the 31st of August and Sunday the 6th of September: the
        // week a salesperson plans, not a Sunday-to-Saturday wall calendar.
        $this->assertStringContainsString('31/08', $html);
        $this->assertStringContainsString('06/09', $html);
    }

    public function test_a_task_lands_in_the_column_of_the_day_it_is_due(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $this->task($customer, 'Enviar proposta', '2026-09-04');

        $html = $this->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Enviar proposta', $html);
        $this->assertStringContainsString('Joana', $html);
    }

    #[DataProvider('boardViews')]
    public function test_interaction_history_stays_off_the_agenda(string $scope, bool $json): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Contato sem compromisso');

        foreach (InteractionType::cases() as $type) {
            $this->interaction($customer, $type, '2026-09-02 14:32:00');
        }

        $url = route('calendar.index', ['filter' => ['scope' => $scope]]);
        $response = ($json ? $this->getJson($url) : $this->get($url))->assertOk();
        $html = $json ? $response->json('updatableSlots.0.content') : $response->getContent();

        $this->assertStringNotContainsString('Contato sem compromisso', $html);
        $this->assertStringNotContainsString('14:32', $html);
        $this->assertStringNotContainsString('interação(ões)', $html);
    }

    public static function boardViews(): array
    {
        return [
            'mine page' => ['mine', false],
            'team page' => ['team', false],
            'mine slot' => ['mine', true],
            'team slot' => ['team', true],
        ];
    }

    public function test_a_week_outside_the_current_one_is_reachable_by_url(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $this->task($customer, 'Tarefa da semana que vem', '2026-09-10');

        $this->get(route('calendar.index'))
            ->assertOk()
            ->assertDontSee('Tarefa da semana que vem');

        $this->get(route('calendar.index', ['filter' => ['week' => '2026-09-10']]))
            ->assertOk()
            ->assertSee('Tarefa da semana que vem')
            ->assertSee('7 – 13 de setembro de 2026');
    }

    /**
     * The board is an updatable slot, so the arrows and the date picker swap it
     * without reloading the navigation around them.
     */
    public function test_it_answers_json_with_the_board_slot(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $this->task($customer, 'Enviar proposta', '2026-09-04');

        $slot = $this->getJson(route('calendar.index'))->assertOk()->json('updatableSlots.0');

        $this->assertSame('calendar-board-slot', $slot['id']);
        $this->assertStringContainsString('Enviar proposta', $slot['content']);
    }

    /**
     * The bug this exists for: the navigator started *outside* the slot, so an
     * arrow click replaced the columns and left the label naming last week —
     * and left each arrow carrying the week it had first been rendered with, so
     * a second click re-requested the week already on screen and the page
     * looked frozen behind a perfectly good 200.
     *
     * Anything derived from the week on screen has to come back with it.
     */
    public function test_the_slot_carries_the_navigation_for_the_week_it_shows(): void
    {
        $this->signIn();

        $content = $this->getJson(route('calendar.index', ['filter' => ['week' => '2026-09-10']]))
            ->assertOk()
            ->json('updatableSlots.0.content');

        // The label names the week that was asked for, not the one the page
        // happened to open on.
        $this->assertStringContainsString('7 – 13 de setembro de 2026', $content);

        // And the arrows carry *its* neighbours: 31/08 behind, 14/09 ahead.
        $this->assertStringContainsString('2026-08-31', $content);
        $this->assertStringContainsString('2026-09-14', $content);

        // The date field is the single source the arrows write into, so it has
        // to agree with them.
        $this->assertStringContainsString('value="2026-09-07"', $content);
    }

    /**
     * "Esta semana" is only worth showing when it goes somewhere.
     */
    public function test_the_shortcut_back_to_today_appears_only_away_from_this_week(): void
    {
        $this->signIn();

        $this->get(route('calendar.index'))->assertOk()->assertDontSee('Esta semana');
        $this->get(route('calendar.index', ['filter' => ['week' => '2026-09-28']]))
            ->assertOk()
            ->assertSee('Esta semana');
    }

    /**
     * Seven columns wide enough to read do not fit a 1180px reading column, and
     * this is the one page that is scanned sideways rather than read.
     */
    public function test_the_agenda_uses_the_whole_window(): void
    {
        $this->signIn();

        // `@class` appends the conditional utilities, so the assertion is on
        // the constraint itself rather than on a neighbouring class it happens
        // to sit next to today.
        $this->get(route('calendar.index'))
            ->assertOk()
            ->assertDontSee('max-w-[1180px]', false);

        // Every other page keeps the reading column.
        $this->get(route('customers.index'))
            ->assertOk()
            ->assertSee('max-w-[1180px]', false);
    }

    /**
     * The board fits the window and each day scrolls inside itself, rather than
     * the busiest day of the week deciding how tall the page is.
     *
     * Asserted as markup because that is where it lives — but each of these is
     * a distinct load-bearing piece: `main` filling the window's frame instead
     * of growing (the frame is `h-dvh`, and the page's scroll container stays
     * out of the way — `LayoutChromeTest`), the `min-h-0` that lets a flex
     * child shrink below its content, and the day's own scrollport.
     * Drop any one and the columns grow the page again.
     */
    public function test_the_board_fits_the_window_and_each_day_scrolls_on_its_own(): void
    {
        $this->signIn();

        $html = $this->get(route('calendar.index'))->assertOk()->getContent();

        // Read the `<main>` element's own classes rather than searching the
        // page: `@class` appends the conditional utilities, and both of these
        // appear elsewhere in the layout, so a loose `assertStringContainsString`
        // passes with the thing under test removed.
        $main = $this->mainClasses($html);

        $this->assertStringContainsString('flex min-h-0 w-full flex-1 flex-col', $main);

        // Bottom padding on a page that has to end exactly at the fold is what
        // pushes it past one.
        $this->assertStringNotContainsString('pb-20', $main);

        // A flex child's minimum is its content, so without `min-h-0` the board
        // refuses to shrink and the busiest day of the week decides how tall
        // the page is — the exact thing filling the frame was meant to stop.
        $this->assertStringContainsString('class="mt-6 min-h-0 flex-1"', $html);

        // One scrollport per day, so a busy Thursday scrolls inside its own
        // column instead of making the whole week taller than the window.
        $this->assertSame(
            7,
            substr_count($html, 'flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto'),
            'Cada uma das sete colunas precisa rolar por conta própria.',
        );

        // And no other page is made to fit the window.
        $this->assertStringNotContainsString(
            'flex-1',
            $this->mainClasses($this->get(route('customers.index'))->assertOk()->getContent()),
        );
    }

    // ------------------------------------------------------------------ scope

    public function test_it_shows_only_my_customers_by_default(): void
    {
        $user = $this->signIn();
        $colleague = User::factory()->create(['organization_id' => $user->organization_id, 'name' => 'Colega']);

        $this->task($this->customer($user, 'Meu cliente'), 'Minha tarefa', '2026-09-04');
        $this->task($this->customer($colleague, 'Cliente do colega'), 'Tarefa do colega', '2026-09-04');

        $this->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Minha tarefa')
            ->assertDontSee('Tarefa do colega');
    }

    public function test_the_team_scope_widens_to_the_organization_and_names_who_is_responsible(): void
    {
        $user = $this->signIn();
        $colleague = User::factory()->create(['organization_id' => $user->organization_id, 'name' => 'Colega']);

        $this->task($this->customer($colleague, 'Cliente do colega'), 'Tarefa do colega', '2026-09-04');

        $this->get(route('calendar.index', ['filter' => ['scope' => 'team']]))
            ->assertOk()
            ->assertSee('Tarefa do colega')
            ->assertSee('Colega');
    }

    /**
     * Widening stops at the tenant. The global scope and RLS answer that, and
     * this is the assertion that says so out loud.
     */
    public function test_the_team_scope_stops_at_the_organization(): void
    {
        $this->signIn();

        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->task($this->customer($stranger, 'De outra organização'), 'Tarefa alheia', '2026-09-04');

        $this->get(route('calendar.index', ['filter' => ['scope' => 'team']]))
            ->assertOk()
            ->assertDontSee('Tarefa alheia');
    }

    public function test_a_busy_day_keeps_every_commitment_including_those_extracted_from_whatsapp(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $message = $this->interaction($customer, InteractionType::WhatsApp, '2026-09-02 09:05:00');
        $titles = [];

        foreach (AgendaEntryKind::cases() as $kind) {
            foreach (AgendaEntrySource::cases() as $source) {
                $title = $kind->label().' '.$source->value;
                $titles[] = $title;
                $this->task($customer, $title, '2026-09-02')->update([
                    'kind' => $kind,
                    'source' => $source,
                    'interaction_id' => $source === AgendaEntrySource::Auto ? $message->id : null,
                ]);
            }
        }

        $this->task($customer, 'Tarefa já concluída', '2026-09-02')->update(['done' => true]);

        $this->get(route('calendar.index'))
            ->assertOk()
            ->assertSee($titles)
            ->assertSee('Tarefa já concluída')
            ->assertDontSee('09:05');
    }

    /**
     * The week comes off a query string, so a hand-edited one is somebody
     * editing the URL — it shows this week rather than a 500.
     */
    public function test_a_week_that_is_not_a_date_falls_back_to_this_one(): void
    {
        $this->signIn();

        $this->get(route('calendar.index', ['filter' => ['week' => 'ontem']]))
            ->assertOk()
            ->assertSee('31 de agosto – 6 de setembro de 2026');
    }

    public function test_it_needs_a_signed_in_user(): void
    {
        $this->get(route('calendar.index'))->assertRedirect(route('login.create'));
    }

    /**
     * The class attribute of the page's `<main>`, which is where the two width
     * and height decisions land.
     */
    private function mainClasses(string $html): string
    {
        preg_match('/<main[^>]*class="([^"]*)"/', $html, $matches);

        $this->assertNotEmpty($matches, 'Não achei o <main> da página.');

        return $matches[1];
    }

    // --------------------------------------------------------------- fixtures

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);

        return $user;
    }

    private function customer(User $owner, string $name): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => $name,
        ]);
    }

    private function task(Customer $customer, string $title, string $due): AgendaEntry
    {
        return AgendaEntry::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'title' => $title,
            'due_date' => $due,
        ]);
    }

    private function interaction(Customer $customer, InteractionType $type, string $at): Interaction
    {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'type' => $type,
            'content' => 'Conteúdo',
            'occurred_at' => $at,
        ]);
    }
}
