<?php

namespace Tests\Feature;

use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The customer's agenda: tasks to finish and events to attend, sharing one
 * table and differing in exactly one thing — whether "concluída" means
 * anything.
 *
 * That difference is stated in three places on purpose, and each one is tested
 * here: the panel draws no checkbox on an event, the controller refuses the
 * toggle because a button is not a permission, and the database refuses it
 * because neither of the first two is where a future caller will look.
 */
class AgendaEntryTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_creates_a_task_and_returns_the_updated_slot(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $response = $this->postJson(route('customers.agenda.store', $customer), [
            'kind' => 'task',
            'title' => 'Enviar proposta',
        ])->assertOk()->assertJsonPath('message', 'Tarefa criada.');

        $this->assertDatabaseHas('agenda_entries', [
            'customer_id' => $customer->id,
            'title' => 'Enviar proposta',
            'kind' => 'task',
            'source' => 'manual',
            'done' => false,
        ]);

        $slot = $response->json('updatableSlots.0');
        $this->assertSame('customer-agenda-slot', $slot['id']);
        $this->assertStringContainsString('Enviar proposta', $slot['content']);
    }

    public function test_it_creates_an_event_with_a_time_and_a_description(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->postJson(route('customers.agenda.store', $customer), [
            'kind' => 'event',
            'title' => 'Reunião de fechamento',
            'description' => 'Levar a proposta impressa.',
            'due_date' => now()->addDay()->toDateString(),
            'start_time' => '15:30',
        ])->assertOk()->assertJsonPath('message', 'Evento criado.');

        $entry = AgendaEntry::sole();

        $this->assertSame(AgendaEntryKind::Event, $entry->kind);
        $this->assertSame('15:30', $entry->time());
        $this->assertSame('Levar a proposta impressa.', $entry->description);
    }

    /**
     * An event happens on a day or it is not an event. A task does not need
     * one: "ligar quando sobrar um tempo" is a legitimate note to self, and
     * refusing it would push people back to their phone's notes app.
     */
    public function test_an_event_needs_a_date_and_a_task_does_not(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        // `bootstrap/app.php` answers a JSON validation failure with a toast,
        // not with an `errors` bag — so the message is what there is to assert.
        $this->postJson(route('customers.agenda.store', $customer), [
            'kind' => 'event',
            'title' => 'Reunião sem dia',
        ])->assertStatus(422)->assertJsonPath('message', 'Um evento precisa de uma data.');

        $this->postJson(route('customers.agenda.store', $customer), [
            'kind' => 'task',
            'title' => 'Ligar quando sobrar um tempo',
        ])->assertOk();

        $this->assertSame(1, AgendaEntry::count());
    }

    /**
     * `15:00` parsed as a *date* is today at three in the afternoon, which
     * validates and then writes a timestamp into a `time` column. The rule is
     * `date_format:H:i`, which is also what `<input type="time">` submits.
     */
    /**
     * A promise is not a kind a person may choose.
     *
     * It records that the customer *said* something, and it carries the
     * sentence plus the message that prove it — `RecordPendingRequests` is the
     * only writer. Posted here both would be empty, and the entry would assert
     * a commitment on a customer's behalf with nothing behind it.
     *
     * Asserted against the validator rather than against the picker, because
     * the assistant's `CreateAgendaEntryCommand` posts through this same rule
     * and never sees the form: a kind the UI stops offering is not a rule.
     */
    public function test_a_promise_cannot_be_created_by_hand(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->postJson(route('customers.agenda.store', $customer), [
            'kind' => 'promise',
            'title' => 'Retorno do sócio',
        ])->assertStatus(422)
            // The app answers a refusal as a toast rather than as Laravel's
            // `errors` bag — `bootstrap/app.php` reshapes it — so this asserts
            // what the salesperson is actually shown. In Portuguese, because
            // `validation.enum` had no pt_BR entry and every `Rule::enum()` in
            // the app was answering in English.
            ->assertJsonPath('message', 'O kind selecionado é inválido.');

        $this->assertDatabaseCount('agenda_entries', 0);
    }

    public function test_a_time_that_is_not_a_time_is_refused(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->postJson(route('customers.agenda.store', $customer), [
            'kind' => 'task',
            'title' => 'Ligar',
            'start_time' => 'amanhã de manhã',
        ])->assertStatus(422);

        $this->assertSame(0, AgendaEntry::count());
    }

    public function test_it_toggles_a_task(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $task = $this->entry($customer, 'Confirmar reunião');

        $this->patchJson(route('customers.agenda.toggle', [$customer, $task]))
            ->assertOk()
            ->assertJsonPath('message', 'Tarefa concluída.');

        $this->assertDatabaseHas('agenda_entries', [
            'id' => $task->id,
            'done' => true,
        ]);

        $this->patchJson(route('customers.agenda.toggle', [$customer, $task]))
            ->assertOk()
            ->assertJsonPath('message', 'Tarefa reaberta.');
    }

    /** A promise is the customer's: kept, not finished. */
    public function test_it_marks_a_promise_as_kept(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $promise = $this->entry($customer, 'Retorno da Joana sobre o sócio', ['kind' => AgendaEntryKind::Promise, 'source' => AgendaEntrySource::Auto]);

        $this->patchJson(route('customers.agenda.toggle', [$customer, $promise]))
            ->assertOk()
            ->assertJsonPath('message', 'Promessa marcada como cumprida.');

        $this->patchJson(route('customers.agenda.toggle', [$customer, $promise]))
            ->assertOk()
            ->assertJsonPath('message', 'Promessa reaberta.');
    }

    /**
     * An event is over when its moment passes; there is nothing to complete.
     * The panel draws no checkbox on one — and this is the check behind it,
     * because a button is not a permission.
     */
    public function test_an_event_cannot_be_completed(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $event = $this->entry($customer, 'Reunião', ['kind' => AgendaEntryKind::Event]);

        $this->patchJson(route('customers.agenda.toggle', [$customer, $event]))->assertForbidden();

        $this->assertFalse($event->fresh()->done);
    }

    /**
     * The same rule one level down, where no controller can be skipped.
     *
     * Two checks of one invariant is not belt and braces here: the controller's
     * is what turns this into an answer instead of a 500, and this one is what
     * catches the caller nobody has written yet — a seeder, a console command,
     * an import.
     */
    public function test_the_database_refuses_a_completed_event(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $event = $this->entry($customer, 'Reunião', ['kind' => AgendaEntryKind::Event]);

        $this->expectException(QueryException::class);

        AgendaEntry::withoutGlobalScopes()->where('id', $event->id)->update(['done' => true]);
    }

    /**
     * A salesperson has to be able to tell what they wrote from what a model
     * inferred — deleting an automatic entry is how somebody disagrees with it,
     * and disagreeing with your own note makes no sense.
     */
    public function test_only_an_automatic_entry_says_where_it_came_from(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->entry($customer, 'Escrita por mim');
        $this->entry($customer, 'Deduzida da conversa', ['source' => AgendaEntrySource::Auto]);

        $content = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        $this->assertSame(1, substr_count($content, 'Sugerida pelo assistente'));
    }

    public function test_it_deletes_an_entry(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $task = $this->entry($customer, 'Confirmar reunião');

        $response = $this->deleteJson(route('customers.agenda.destroy', [$customer, $task]))->assertOk();

        // Soft-deleted, not gone: throwing an entry away is how somebody
        // disagrees with what the scan inferred, and that disagreement is the
        // one signal saying whether anybody reads these at all.
        $this->assertSoftDeleted($task);

        $slot = $response->json('updatableSlots.0');
        $this->assertSame('customer-agenda-slot', $slot['id']);
        $this->assertStringNotContainsString('Confirmar reunião', $slot['content']);
    }

    // ------------------------------------------------------------ editing in place

    public function test_it_edits_the_title_the_details_and_the_day(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $entry = $this->entry($customer, 'Mandar proposta', ['source' => AgendaEntrySource::Auto]);

        $response = $this->putJson(route('customers.agenda.update', [$customer, $entry]), [
            'title' => 'Mandar proposta revisada',
            'description' => 'Com o desconto de 5%',
            'due_date' => '2026-12-01',
        ])->assertOk()->assertJsonPath('message', 'Alterações salvas.');

        $entry->refresh();
        $this->assertSame('Mandar proposta revisada', $entry->title);
        $this->assertSame('Com o desconto de 5%', $entry->description);
        $this->assertSame('2026-12-01', $entry->due_date->toDateString());
        // Where it came from and what it is stay as they were.
        $this->assertSame(AgendaEntrySource::Auto, $entry->source);
        $this->assertSame(AgendaEntryKind::Task, $entry->kind);
        $this->assertStringContainsString('Mandar proposta revisada', $response->json('updatableSlots.0.content'));
    }

    public function test_an_event_keeps_its_day_and_a_task_may_lose_it(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $event = $this->entry($customer, 'Reunião', ['kind' => AgendaEntryKind::Event]);
        $task = $this->entry($customer, 'Ligar');

        $this->putJson(route('customers.agenda.update', [$customer, $event]), ['title' => 'Reunião', 'due_date' => null])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Um evento precisa de uma data.');

        $this->putJson(route('customers.agenda.update', [$customer, $task]), ['title' => 'Ligar', 'due_date' => null])->assertOk();
        $this->assertNull($task->fresh()->due_date);
    }

    public function test_another_organization_cannot_edit_it(): void
    {
        $owner = $this->signIn();
        $customer = $this->customer($owner, 'Joana');
        $entry = $this->entry($customer, 'Mandar proposta');

        $this->signIn();
        $this->putJson(route('customers.agenda.update', [$customer, $entry]), ['title' => 'x'])->assertNotFound();

        $this->assertSame('Mandar proposta', Tenancy::runFor($owner->organization_id, fn () => $entry->fresh()->title));
    }

    public function test_the_section_keeps_its_forms_folded_until_asked(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $entry = $this->entry($customer, 'Mandar proposta');

        $content = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-section-title[^>]*>\s*Agenda\s*</', $content);
        // A link under the list opens the form, which starts hidden — the way
        // "Novo negócio" does (owner, 2026-11-11), not a button in the heading.
        $this->assertMatchesRegularExpression('~id="customer-'.$customer->id.'-agenda-form" class="[^"]*\bhidden\b~', $content);
        $this->assertMatchesRegularExpression('~data-ak-toggle="customer-'.$customer->id.'-agenda-form"[^>]*>.*?Nova tarefa ou evento~s', $content);
        $this->assertStringNotContainsString('aria-label="Criar tarefa ou evento"', $content);
        // A row opens the entry in the modal, where it is edited and deleted.
        $this->assertStringContainsString('data-ak-modal-url="'.e(route('customers.agenda.show', [$customer, $entry])).'"', $content);
        $this->assertStringNotContainsString('id="entry-'.$entry->id.'-edit"', $content);
    }

    // ---------------------------------------- a reading that looks like a repeat

    /**
     * The flag is shown where it can be answered, and nowhere else.
     *
     * The scan writes every reading, including the ones it believes restate
     * something already on the agenda — dropping one was the first design and
     * it traded a visible mistake for an invisible one. What the flag buys is
     * that the row stays off the digest, the calendar and the dashboard, and
     * that this screen asks the question instead of quietly repeating itself.
     */
    public function test_the_panel_says_what_a_flagged_entry_looks_like_a_repeat_of(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $original = $this->entry($customer, 'Executar a instalação no galpão', [
            'source' => AgendaEntrySource::Auto,
        ]);

        $this->entry($customer, 'Realizar a instalação no galpão', [
            'source' => AgendaEntrySource::Auto,
            'duplicate_of_id' => $original->id,
        ]);

        $content = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        // Both rows are there — nothing was thrown away — and only the second
        // one carries the question.
        $this->assertStringContainsString('Realizar a instalação no galpão', $content);
        $this->assertStringContainsString('Parece repetir', $content);
        $this->assertStringContainsString('São diferentes', $content);
        $this->assertStringContainsString('É repetida, apagar', $content);
        $this->assertSame(1, substr_count($content, 'Parece repetir'));
    }

    /**
     * A flag pointing at an entry somebody deleted still asks its question.
     *
     * Deleting is how a salesperson disagrees with a suggestion, so this is the
     * ordinary state of the entry a flag points at, not an edge. Loaded without
     * `withTrashed()` the relation read as null: the row was shown with no
     * question at all, looking like a fresh suggestion, while the flag still
     * kept it off the digest.
     */
    public function test_the_panel_says_when_the_entry_a_flag_points_at_was_deleted(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $original = $this->entry($customer, 'Enviar a proposta revisada', [
            'source' => AgendaEntrySource::Auto,
        ]);

        $this->entry($customer, 'Mandar a proposta revisada', [
            'source' => AgendaEntrySource::Auto,
            'duplicate_of_id' => $original->id,
        ]);

        $original->delete();

        $this->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertSee('Parece repetir “Enviar a proposta revisada”, que foi apagada', false)
            ->assertSee('São diferentes');
    }

    /**
     * "These are two different things" is one tap, and it is the whole
     * operation: a null column is an ordinary entry, back on every read-out.
     */
    public function test_separating_an_entry_clears_the_flag(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $original = $this->entry($customer, 'Enviar a proposta revisada');
        $flagged = $this->entry($customer, 'Enviar a proposta comercial', [
            'duplicate_of_id' => $original->id,
        ]);

        $response = $this->patchJson(route('customers.agenda.separate', [$customer, $flagged]))->assertOk();

        $this->assertNull($flagged->fresh()->duplicate_of_id);

        $slot = $response->json('updatableSlots.0');
        $this->assertStringNotContainsString('Parece repetir', $slot['content']);
    }

    /**
     * Throwing away the entry a flag points at must release the flagged row,
     * not take it down or strand it.
     *
     * A soft delete leaves the pointer intact on purpose — the original is
     * still the thing this restates, and `withTrashed()` is how the panel and
     * the scan both still see it. A force delete is the one that has to null
     * the column, which is what `nullOnDelete()` is for, and a NOT NULL column
     * told to do that aborts the parent delete with a 23502 instead.
     */
    public function test_force_deleting_the_original_releases_what_pointed_at_it(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $original = $this->entry($customer, 'Enviar a proposta revisada');
        $flagged = $this->entry($customer, 'Enviar proposta revisada', [
            'duplicate_of_id' => $original->id,
        ]);

        $original->forceDelete();

        $this->assertModelExists($flagged);
        $this->assertNull($flagged->fresh()->duplicate_of_id);
    }

    public function test_an_entry_from_another_organization_is_not_reachable(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirCustomer = $this->customer($stranger, 'De outra organização');
        $theirTask = $this->entry($theirCustomer, 'Tarefa alheia');

        $this->signIn();

        $this->patchJson(route('customers.agenda.toggle', [$theirCustomer, $theirTask]))->assertNotFound();
        $this->deleteJson(route('customers.agenda.destroy', [$theirCustomer, $theirTask]))->assertNotFound();
        $this->patchJson(route('customers.agenda.separate', [$theirCustomer, $theirTask]))->assertNotFound();
    }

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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(Customer $customer, string $title, array $attributes = []): AgendaEntry
    {
        return AgendaEntry::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'kind' => AgendaEntryKind::Task,
            'title' => $title,
            'due_date' => now()->addDay()->toDateString(),
            'source' => AgendaEntrySource::Manual,
            ...$attributes,
        ]);
    }
}
