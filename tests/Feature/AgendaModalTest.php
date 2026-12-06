<?php

namespace Tests\Feature;

use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\LaneColor;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\View\Components\Agenda\EntryDetails;
use App\View\Components\Agenda\EntryStatus;
use App\View\Components\Calendar\Board;
use App\View\Components\Customers\Agenda;
use App\View\Components\Profile\HomeAgenda;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * An agenda entry opens in one modal from every list of it — the board, the
 * home, the customer's agenda — and what is done there comes back as the
 * screen underneath (`App\Support\Agenda\EntryContext`). Plus the board's
 * "Atrasadas" column and the page without the row that repeated its name.
 */
class AgendaModalTest extends TestCase
{
    use RefreshesTenantDatabase;

    /** Thursday. The week runs Mon 31/08 → Sun 06/09. */
    private const TODAY = '2026-09-03 09:00:00';

    private User $seller;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY));

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->actingAs($this->seller);

        $this->customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id,
            'assigned_to' => $this->seller->id,
            'created_by' => $this->seller->id,
            'name' => 'Joana Prado',
        ]);
    }

    // ------------------------------------------------------------- the modal

    public function test_the_modal_shows_the_entry_and_every_act_on_it(): void
    {
        $entry = $this->entry('Mandar a proposta', ['description' => 'Com o desconto de 5%']);

        $content = $this->getJson(route('customers.agenda.show', [$this->customer, $entry]))->assertOk()->json('content');

        $this->assertStringContainsString('id="'.EntryDetails::SLOT_ID.'"', $content);
        $this->assertStringContainsString('Mandar a proposta', $content);
        $this->assertStringContainsString('Com o desconto de 5%', $content);
        $this->assertStringContainsString('Joana Prado', $content);
        $this->assertStringContainsString('Sexta-feira, 04/09', $content);
        $this->assertStringContainsString('Concluir', $content);
        $this->assertStringContainsString('Sim, apagar', $content);
        $this->assertStringContainsString(route('customers.agenda.update', [$this->customer, $entry]), $content);
    }

    /**
     * Title, day and details are edited where they are read, each its own
     * `x-forms.inline-edit` sending PUT — the entry's PATCH is "concluir", so
     * the component's default verb would finish the task instead of saving.
     * No "Editar" to press first, and no second form for the same fields.
     */
    public function test_the_fields_are_edited_in_place(): void
    {
        $entry = $this->entry('Mandar a proposta', ['description' => 'Com o desconto de 5%']);

        $content = $this->getJson(route('customers.agenda.show', [$this->customer, $entry, 'context' => ['page' => 'home']]))->json('content');

        $this->assertSame(3, substr_count($content, 'data-ak-inline-edit '));
        foreach (['title', 'due_date', 'description'] as $field) {
            $this->assertMatchesRegularExpression('~name="_method" value="PUT">.*?name="context\[page\]" value="home".*?name="'.$field.'"~s', $content);
        }
        $this->assertMatchesRegularExpression('~<textarea name="description"[^>]*>Com o desconto de 5%</textarea>~', $content);
        $this->assertStringNotContainsString('>Salvar<', $content);
        $this->assertStringNotContainsString('Editar</', $content);
    }

    /** An event happens and is over; there is nothing to finish. */
    public function test_an_event_offers_no_concluir(): void
    {
        $entry = $this->entry('Visita', ['kind' => AgendaEntryKind::Event, 'start_time' => '14:00']);

        $content = $this->getJson(route('customers.agenda.show', [$this->customer, $entry]))->assertOk()->json('content');

        $this->assertStringContainsString('às 14:00', $content);
        $this->assertStringNotContainsString('Concluir', $content);
    }

    public function test_another_organizations_entry_does_not_open(): void
    {
        $other = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirs = Customer::withoutGlobalScopes()->create([
            'organization_id' => $other->organization_id, 'assigned_to' => $other->id, 'created_by' => $other->id, 'name' => 'Outro',
        ]);
        $entry = AgendaEntry::withoutGlobalScopes()->create([
            'organization_id' => $other->organization_id, 'customer_id' => $theirs->id, 'kind' => AgendaEntryKind::Task,
            'title' => 'Segredo', 'source' => AgendaEntrySource::Manual,
        ]);

        $this->getJson(route('customers.agenda.show', [$theirs->id, $entry->id]))->assertNotFound();
    }

    public function test_a_context_naming_no_screen_is_refused(): void
    {
        $entry = $this->entry('Ligar');

        $this->getJson(route('customers.agenda.show', [$this->customer, $entry, 'context' => ['page' => 'qualquer']]))
            ->assertUnprocessable();
    }

    // ------------------------------------------ the screen underneath, redrawn

    public function test_finishing_from_the_board_redraws_the_board_and_the_modal(): void
    {
        $entry = $this->entry('Ligar', ['due_date' => '2026-09-04']);

        $slots = $this->patchJson(route('customers.agenda.toggle', [$this->customer, $entry]), [
            'context' => ['page' => 'board', 'week' => '2026-09-03', 'scope' => 'mine'],
        ])->assertOk()->json('updatableSlots');

        $this->assertSame([Agenda::SLOT_ID, Board::SLOT_ID, EntryDetails::SLOT_ID], array_column($slots, 'id'));
        $this->assertTrue($entry->refresh()->done);
        $this->assertMatchesRegularExpression('~data-entry-id="'.$entry->id.'"\s+data-done="true"~', $slots[1]['content']);
        $this->assertStringContainsString('Reabrir', $slots[2]['content']);
    }

    /** The board's slot is for the week on screen, not the current one. */
    public function test_the_board_comes_back_for_the_week_it_was_opened_from(): void
    {
        $entry = $this->entry('Ligar', ['due_date' => '2026-09-16']);

        $slots = $this->putJson(route('customers.agenda.update', [$this->customer, $entry]), [
            'title' => 'Ligar de novo', 'due_date' => '2026-09-16',
            'context' => ['page' => 'board', 'week' => '2026-09-14', 'scope' => 'mine'],
        ])->assertOk()->json('updatableSlots');

        $this->assertStringContainsString('Ligar de novo', $slots[1]['content']);
        $this->assertStringContainsString('14/09', $slots[1]['content']);
        $this->assertSame('Ligar de novo', $entry->refresh()->title);
    }

    public function test_editing_from_the_home_redraws_the_home(): void
    {
        $entry = $this->entry('Ligar');

        $slots = $this->putJson(route('customers.agenda.update', [$this->customer, $entry]), [
            'title' => 'Ligar para a Joana', 'due_date' => '2026-09-04',
            'context' => ['page' => 'home'],
        ])->assertOk()->json('updatableSlots');

        $this->assertSame([Agenda::SLOT_ID, HomeAgenda::SLOT_ID, EntryStatus::SLOT_ID], array_column($slots, 'id'));
        $this->assertStringContainsString('Ligar para a Joana', $slots[1]['content']);
    }

    /**
     * One field saved in place: the screen underneath and the word beside the
     * day come back, the modal does not — redrawn, it would take the person
     * out of the next field they had clicked into. The field redraws itself
     * from what was stored, and the day from how it reads.
     */
    public function test_a_field_saved_in_place_answers_with_what_it_stored_and_leaves_the_modal(): void
    {
        $entry = $this->entry('Ligar', ['due_date' => '2026-09-04']);

        $response = $this->putJson(route('customers.agenda.update', [$this->customer, $entry]), [
            'due_date' => '2026-09-02',
            'context' => ['page' => 'board', 'week' => '2026-09-03', 'scope' => 'mine'],
        ])->assertOk();

        $this->assertSame([Agenda::SLOT_ID, Board::SLOT_ID, EntryStatus::SLOT_ID], array_column($response->json('updatableSlots'), 'id'));
        $this->assertSame('2026-09-02', $response->json('inlineValue'));
        $this->assertSame('Quarta-feira, 02/09', $response->json('inlineDisplay'));
        $this->assertStringContainsString('Atrasada', $response->json('updatableSlots.2.content'));
        $this->assertSame('Ligar', $entry->refresh()->title);
    }

    /** What the field shows after a save is the stored text, details included. */
    public function test_each_field_answers_with_its_own_value(): void
    {
        $entry = $this->entry('Ligar');
        $url = route('customers.agenda.update', [$this->customer, $entry]);

        $this->putJson($url, ['title' => 'Ligar de novo'])->assertJsonPath('inlineValue', 'Ligar de novo')->assertJsonPath('inlineDisplay', null);
        $this->putJson($url, ['description' => "Linha 1\nLinha 2"])->assertJsonPath('inlineValue', "Linha 1\nLinha 2");
        $this->putJson($url, ['due_date' => null])->assertJsonPath('inlineValue', '')->assertJsonPath('inlineDisplay', '');

        $entry->refresh();
        $this->assertSame('Ligar de novo', $entry->title);
        $this->assertNull($entry->due_date);
    }

    /**
     * An event needs its day — asked only of a save that touches the day, or
     * renaming an event in place would be refused for a date it never sent.
     */
    public function test_an_events_day_is_asked_for_only_when_it_is_the_field_saved(): void
    {
        $event = $this->entry('Visita', ['kind' => AgendaEntryKind::Event, 'start_time' => '14:00']);
        $url = route('customers.agenda.update', [$this->customer, $event]);

        $this->putJson($url, ['title' => 'Visita técnica'])->assertOk();
        $this->putJson($url, ['due_date' => ''])->assertUnprocessable()->assertJsonPath('message', 'Um evento precisa de uma data.');

        $this->assertSame('2026-09-04', $event->refresh()->due_date->toDateString());
    }

    // ------------------------------------------- the answer, said on the entry

    /**
     * "Tarefa concluída." is said on the entry, not in the toast at the top of
     * the page: the response names the label, and every redrawn copy of the
     * entry carries it.
     */
    public function test_finishing_names_the_label_on_the_entry_it_redraws(): void
    {
        $entry = $this->entry('Ligar', ['due_date' => '2026-09-04']);

        $response = $this->patchJson(route('customers.agenda.toggle', [$this->customer, $entry]), [
            'context' => ['page' => 'board', 'week' => '2026-09-03', 'scope' => 'mine'],
        ])->assertOk();

        $this->assertSame('entry-'.$entry->id, $response->json('messageLabel'));
        $this->assertSame('Tarefa concluída.', $response->json('message'));
        foreach ($response->json('updatableSlots') as $slot) {
            $this->assertStringContainsString('data-ak-message-label="entry-'.$entry->id.'"', $slot['content'], $slot['id']);
        }
    }

    public function test_every_list_of_entries_has_a_place_to_say_the_answer(): void
    {
        $entry = $this->entry('Ligar', ['due_date' => '2026-09-04']);
        $label = 'data-ak-message-label="entry-'.$entry->id.'"';

        $this->get(route('calendar.index'))->assertSee($label, false);
        $this->get(route('profile.show', $this->seller))->assertSee($label, false);
        $this->get(route('customers.show', $this->customer))->customerPanel()->assertSee($label, false);
    }

    /** Deleting has no entry left to say it on: that one stays a toast. */
    public function test_deleting_names_no_label(): void
    {
        $entry = $this->entry('Ligar');

        $this->deleteJson(route('customers.agenda.destroy', [$this->customer, $entry]))
            ->assertOk()
            ->assertJsonMissingPath('messageLabel');
    }

    public function test_deleting_closes_the_modal_and_takes_the_card_off_the_board(): void
    {
        $entry = $this->entry('Ligar', ['due_date' => '2026-09-04']);

        $response = $this->deleteJson(route('customers.agenda.destroy', [$this->customer, $entry]), [
            'context' => ['page' => 'board', 'week' => '2026-09-03', 'scope' => 'mine'],
        ])->assertOk();

        $this->assertSame('main-modal', $response->json('modalIdToClose'));
        $this->assertSame([Agenda::SLOT_ID, Board::SLOT_ID], array_column($response->json('updatableSlots'), 'id'));
        $this->assertStringNotContainsString('data-entry-id="'.$entry->id.'"', $response->json('updatableSlots.1.content'));
    }

    /** The panel's own box, with no context, answers as it always did. */
    public function test_the_customer_panel_still_answers_with_its_own_slot(): void
    {
        $entry = $this->entry('Ligar');

        $slots = $this->patchJson(route('customers.agenda.toggle', [$this->customer, $entry]))->assertOk()->json('updatableSlots');

        $this->assertSame([Agenda::SLOT_ID, EntryDetails::SLOT_ID], array_column($slots, 'id'));
    }

    // --------------------------------------------------------------- the lists

    public function test_every_list_opens_the_entry_in_the_modal_for_its_own_screen(): void
    {
        $entry = $this->entry('Ligar', ['due_date' => '2026-09-04']);

        $board = $this->get(route('calendar.index'))->assertOk()->getContent();
        $home = $this->get(route('profile.show', $this->seller))->assertOk()->getContent();
        $panel = $this->get(route('customers.show', $this->customer))->customerPanel()->assertOk()->getContent();

        $this->assertStringContainsString(e(route('customers.agenda.show', [$this->customer, $entry, 'context' => ['page' => 'board', 'week' => '2026-08-31', 'scope' => 'mine']])), $board);
        $this->assertStringContainsString(e(route('customers.agenda.show', [$this->customer, $entry, 'context' => ['page' => 'home']])), $home);
        $this->assertStringContainsString(e(route('customers.agenda.show', [$this->customer, $entry])), $panel);
    }

    // -------------------------------------------------------------- the board

    public function test_atrasadas_holds_what_slipped_and_shows_each_once(): void
    {
        $lastWeek = $this->entry('Contrato assinado', ['due_date' => '2026-08-25']);
        $monday = $this->entry('Mandar a proposta', ['due_date' => '2026-08-31']);
        // A day the scan filled in is a place on the agenda, not a debt.
        $guessed = $this->entry('Retomar contato', ['due_date' => '2026-08-28', 'source' => AgendaEntrySource::Auto, 'due_quoted' => false]);
        $done = $this->entry('Já feito', ['due_date' => '2026-08-26', 'done' => true]);

        $html = $this->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Atrasadas', $html);
        $this->assertSame(1, substr_count($html, 'data-entry-id="'.$lastWeek->id.'"'));
        $this->assertSame(1, substr_count($html, 'data-entry-id="'.$monday->id.'"'));
        $this->assertStringContainsString('venceu 25/08', $html);
        $this->assertStringContainsString('venceu 31/08', $html);
        $this->assertStringNotContainsString('data-entry-id="'.$guessed->id.'"', $html);
        $this->assertStringNotContainsString('data-entry-id="'.$done->id.'"', $html);
    }

    public function test_another_week_has_no_atrasadas(): void
    {
        $this->entry('Contrato assinado', ['due_date' => '2026-08-25']);

        $this->get(route('calendar.index', ['filter' => ['week' => '2026-09-14']]))
            ->assertOk()
            ->assertDontSee('Atrasadas');
    }

    /**
     * Each column is one hue, MeisterTask-style, and its colour is the
     * browser's to pick. Until somebody does: the weekdays one quiet colour,
     * the weekend another, "Atrasadas" red (owner, 2026-11-11).
     */
    public function test_every_column_wears_its_default_colour(): void
    {
        $this->entry('Contrato assinado', ['due_date' => '2026-08-25']);
        $this->entry('Ligar', ['due_date' => '2026-09-04']);

        $html = $this->get(route('calendar.index'))->assertOk()->getContent();

        $defaults = ['late' => 'red', 'mon' => 'slate', 'tue' => 'slate', 'wed' => 'slate', 'thu' => 'slate', 'fri' => 'slate', 'sat' => 'violet', 'sun' => 'violet'];
        foreach ($defaults as $column => $color) {
            $this->assertMatchesRegularExpression('~data-ak-lane="'.$column.'" data-lane="'.$color.'" data-lane-default="'.$color.'"~', $html, $column);
        }

        $this->assertMatchesRegularExpression('~data-ak-lane="late".*?Atrasadas~s', $html);
        // Today (Thursday) says so; Friday counts its one entry.
        $this->assertMatchesRegularExpression('~data-ak-lane="thu".*?Hoje</span>~s', $html);
        $this->assertMatchesRegularExpression('~data-ak-lane="fri".*?>1</span>~s', $html);
    }

    /**
     * The ⋮ on each column offers every colour, the current one ticked, and a
     * way back to the default. Every colour is already a variant on the column,
     * so a pick is one attribute and asks the server for nothing.
     */
    public function test_every_column_offers_every_colour(): void
    {
        $html = $this->get(route('calendar.index'))->assertOk()->getContent();
        $colours = count(LaneColor::cases());

        $this->assertSame(7 * $colours, substr_count($html, 'data-ak-lane-color='));
        $this->assertSame(7, substr_count($html, ' data-ak-lane-reset='));
        $this->assertSame(7, preg_match_all('~data-selected="true"[^>]*data-ak-lane-color~', $html));
        $this->assertMatchesRegularExpression('~data-selected="true"[^>]*class="[^"]*bg-lane-violet[^"]*" data-ak-lane-color="violet"~', $html);

        foreach (LaneColor::cases() as $color) {
            $this->assertStringContainsString('data-['.'lane='.$color->value.']:bg-lane-'.$color->value.'-body', $html);
            $this->assertStringContainsString('group-data-['.'lane='.$color->value.']/lane:bg-lane-'.$color->value.' ', $html);
        }
    }

    /** An empty Saturday is as wide as a busy Tuesday (owner, 2026-11-11). */
    public function test_the_weekend_is_as_wide_as_the_week(): void
    {
        $html = $this->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertSame(7, preg_match_all('~class="group/lane flex h-full w-76 ~', $html));
        $this->assertStringNotContainsString('w-24', $html);
    }

    /** No row above the page repeating "Agenda": the heading says it. */
    public function test_the_page_has_its_heading_and_no_navbar_row(): void
    {
        $this->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Tarefas, eventos e compromissos, dia a dia.')
            ->assertDontSee('data-navbar-row', false);

        $this->get(route('customers.index'))->assertOk()->assertSee('data-navbar-row', false);
    }

    /** The marker sits on the title's first line, not at the top of the card. */
    public function test_a_cards_marker_is_on_the_titles_line(): void
    {
        $this->entry('Ligar', ['due_date' => '2026-09-04']);
        $this->entry('Visita', ['due_date' => '2026-09-04', 'kind' => AgendaEntryKind::Event, 'start_time' => '14:00']);

        $html = $this->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~data-ak-entry-toggle="\d+"~', $html);
        $this->assertSame(2, preg_match_all('~class="(?:relative z-10 )?flex h-\[1lh\]~', $html));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(string $title, array $attributes = []): AgendaEntry
    {
        return AgendaEntry::withoutGlobalScopes()->create([
            'organization_id' => $this->customer->organization_id,
            'customer_id' => $this->customer->id,
            'kind' => AgendaEntryKind::Task,
            'title' => $title,
            'due_date' => '2026-09-04',
            'source' => AgendaEntrySource::Manual,
            ...$attributes,
        ]);
    }
}
