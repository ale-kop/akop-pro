<?php

namespace Tests\Feature;

use App\Actions\Assistant\Commands\CompleteTaskCommand;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Services\FollowUpQueue;
use App\Support\Tenancy;
use App\View\Components\Customers\Agenda;
use ReflectionMethod;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A date the scan filled in because nobody said one is a place on the agenda,
 * not a deadline, so nobody can be late against it (`AgendaEntry::dueWasGuessed()`).
 *
 * Each screen is asserted in both directions: the same entry with a date
 * somebody did say still has to read as late, or a test passing here would only
 * prove the word is gone.
 */
class GuessedDueDatesTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $seller;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-05 10:00:00');

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->actingAs($this->seller);

        Tenancy::useId($this->seller->organization_id);

        $this->customer = Customer::create(['name' => 'Ricardo Alves', 'assigned_to' => $this->seller->id, 'created_by' => $this->seller->id]);
    }

    public function test_a_guessed_date_is_never_late(): void
    {
        $this->assertFalse($this->entry('Enviar orçamento', quoted: false)->overdue());
        $this->assertTrue($this->entry('Enviar orçamento', quoted: true)->overdue());
        $this->assertTrue($this->entry('Enviar orçamento', source: AgendaEntrySource::Manual)->overdue());
    }

    public function test_it_is_still_past_its_day(): void
    {
        $this->assertTrue($this->entry('Enviar orçamento', quoted: false)->pastItsDay());
    }

    public function test_the_home_does_not_say_it_expired(): void
    {
        $this->entry('Enviar orçamento', quoted: false);

        $this->home()
            ->assertSee('Enviar orçamento')
            ->assertSee('Sem prazo combinado')
            ->assertDontSee('Venceu');
    }

    public function test_the_home_still_says_a_real_date_expired(): void
    {
        $this->entry('Enviar orçamento', quoted: true);

        $this->home()->assertSee('Venceu')->assertDontSee('Sem prazo combinado');
    }

    /** On the third day the fallback would otherwise read "Vence hoje", in orange. */
    public function test_the_home_does_not_say_it_is_due_today_either(): void
    {
        $this->entry('Enviar orçamento', quoted: false, due: '2026-11-05');

        $this->home()->assertDontSee('Vence hoje')->assertSee('Sem prazo combinado');
    }

    public function test_a_promise_with_a_guessed_date_carries_no_date_in_me_devem(): void
    {
        $this->entry('Te responde sobre o orçamento', quoted: false, kind: AgendaEntryKind::Promise);

        $this->home()
            ->assertSee('te responde sobre o orçamento', false)
            ->assertDontSee('03/11');
    }

    public function test_me_devem_still_says_a_real_date_expired(): void
    {
        $this->entry('Te responde sobre o orçamento', quoted: true, kind: AgendaEntryKind::Promise);

        $this->home()->assertSee('venceu 03/11');
    }

    public function test_the_customers_agenda_does_not_paint_it_red(): void
    {
        $this->entry('Enviar orçamento', quoted: false);

        $this->assertStringNotContainsString('text-xs text-bad', Agenda::slot($this->customer)['content']);
    }

    public function test_the_customers_agenda_still_paints_a_real_date_red(): void
    {
        $this->entry('Enviar orçamento', quoted: true);

        $this->assertStringContainsString('text-xs text-bad', Agenda::slot($this->customer)['content']);
    }

    public function test_the_calendar_does_not_mark_it_late(): void
    {
        $this->entry('Enviar orçamento', quoted: false);

        // Not in "Atrasadas", which holds only what is past a day somebody said.
        $this->get(route('calendar.index'))->assertOk()->assertDontSee('Atrasadas')->assertDontSee('venceu');
    }

    public function test_the_calendar_still_marks_a_real_date_late(): void
    {
        $this->entry('Enviar orçamento', quoted: true);

        $this->get(route('calendar.index'))->assertOk()->assertSee('Atrasadas')->assertSee('venceu');
    }

    public function test_it_is_not_asked_about(): void
    {
        $this->entry('Enviar orçamento', quoted: false);

        $this->assertTrue(app(FollowUpQueue::class)->reasonsFor($this->seller, $this->customer)->isEmpty());
    }

    public function test_a_real_date_is_still_asked_about(): void
    {
        $this->entry('Enviar orçamento', quoted: true);

        $this->assertCount(1, app(FollowUpQueue::class)->reasonsFor($this->seller, $this->customer));
    }

    public function test_a_manual_entry_is_still_asked_about(): void
    {
        $this->entry('Enviar orçamento', source: AgendaEntrySource::Manual);

        $this->assertCount(1, app(FollowUpQueue::class)->reasonsFor($this->seller, $this->customer));
    }

    public function test_whatsapp_reads_it_as_having_no_deadline(): void
    {
        $this->assertSame('sem prazo', $this->when($this->entry('Enviar orçamento', quoted: false)));
        $this->assertStringStartsWith('venceu ', $this->when($this->entry('Enviar orçamento', quoted: true)));
    }

    /** A seller who sets a day has said one, and from then on it can be late. */
    public function test_a_day_a_person_chose_counts(): void
    {
        $entry = $this->entry('Enviar orçamento', quoted: false);

        $entry->update(['due_date' => '2026-11-04']);

        $this->assertTrue($entry->fresh()->overdue());
    }

    private function when(AgendaEntry $entry): string
    {
        return (new ReflectionMethod(CompleteTaskCommand::class, 'when'))->invoke(app(CompleteTaskCommand::class), $entry);
    }

    private function home()
    {
        return $this->get(route('profile.show', $this->seller))->assertOk();
    }

    private function entry(
        string $title,
        ?bool $quoted = null,
        AgendaEntrySource $source = AgendaEntrySource::Auto,
        AgendaEntryKind $kind = AgendaEntryKind::Task,
        string $due = '2026-11-03',
    ): AgendaEntry {
        return AgendaEntry::create([
            'customer_id' => $this->customer->id,
            'kind' => $kind,
            'title' => $title,
            'source' => $source,
            'due_date' => $due,
            'due_quoted' => (bool) $quoted,
        ]);
    }
}
