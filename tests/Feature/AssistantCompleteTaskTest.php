<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "concluir" — the first way to tick something off without opening the app.
 *
 * Until this shipped, `AgendaEntryController::toggle()` was the only writer of
 * `agenda_entries.done` in the whole application: somebody working out of
 * WhatsApp could create a task by voice and then had to open a browser to close
 * it. What the suite pins is not the happy path so much as the two properties
 * that make a write on this channel acceptable — it never picks for you, and
 * `desfazer` puts it back.
 */
class AssistantCompleteTaskTest extends TestCase
{
    use DrivesTheAssistant, RefreshesTenantDatabase;

    // ------------------------------------------------------------- the list

    public function test_a_bare_concluir_lists_what_is_open_and_writes_nothing(): void
    {
        $seller = $this->pairedSeller();
        $proposal = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');
        $call = $this->task($seller, 'Joana Prado', 'Ligar de volta');

        // A shortcut: the classifier is never asked, so the fake goes unused.
        $reply = $this->deliver($seller, 'concluir');

        $this->assertStringContainsString('1. Enviar a proposta revisada — Marcos Silva', $reply);
        $this->assertStringContainsString('2. Ligar de volta — Joana Prado', $reply);
        $this->assertStringContainsString('Responda só o número', $reply);

        // Listing is a read. Nothing may be ticked off by asking what is open.
        $this->assertFalse($proposal->fresh()->done);
        $this->assertFalse($call->fresh()->done);
    }

    /**
     * An event is not something anybody concludes — it happens, and then it has
     * happened. Offering one would offer an action the database refuses through
     * `agenda_entries_events_are_never_done`.
     */
    public function test_the_list_never_offers_an_event(): void
    {
        $seller = $this->pairedSeller();
        $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');
        $this->task($seller, 'Joana Prado', 'Reunião de fechamento', [
            'kind' => AgendaEntryKind::Event,
            'due_date' => now()->addDay()->toDateString(),
        ]);

        $reply = $this->deliver($seller, 'concluir');

        $this->assertStringContainsString('Enviar a proposta revisada', $reply);
        $this->assertStringNotContainsString('Reunião de fechamento', $reply);
    }

    /**
     * The promise the conversation scan wrote is on the same list as the task
     * the salesperson typed: both are things that can be kept, and the seller
     * chasing a customer is the person who knows the answer arrived.
     */
    public function test_a_promise_can_be_ticked_off_too(): void
    {
        $seller = $this->pairedSeller();
        $this->task($seller, 'Marina Duarte', 'Retorno da Marina sobre o sócio', [
            'kind' => AgendaEntryKind::Promise,
            'source' => AgendaEntrySource::Auto,
        ]);

        $this->assertStringContainsString(
            '1. Retorno da Marina sobre o sócio — Marina Duarte',
            $this->deliver($seller, 'concluir'),
        );
    }

    public function test_it_says_so_when_there_is_nothing_open(): void
    {
        $seller = $this->pairedSeller();

        $this->assertStringContainsString(
            'nada em aberto',
            $this->deliver($seller, 'concluir'),
        );
    }

    // ------------------------------------------------------------ the number

    public function test_the_number_ticks_off_the_entry_it_named(): void
    {
        $seller = $this->pairedSeller();
        $proposal = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');
        $call = $this->task($seller, 'Joana Prado', 'Ligar de volta');

        $this->deliver($seller, 'concluir');

        $reply = $this->deliver($seller, '2');

        $this->assertStringContainsString('✅ Concluída: Ligar de volta', $reply);
        $this->assertTrue($call->fresh()->done);
        $this->assertFalse($proposal->fresh()->done);
    }

    /**
     * A number with no list behind it is not an answer to anything. It falls
     * through to the classifier like any other message, which is what stops "2"
     * typed an hour later from ticking off whatever now sits at that position.
     */
    public function test_a_number_with_no_list_open_is_not_a_completion(): void
    {
        $seller = $this->pairedSeller();
        $task = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');

        TunedAgent::fake([json_encode(['intent' => 'ajuda', 'customer_name' => null])]);

        $this->deliver($seller, '1');

        $this->assertFalse($task->fresh()->done);
    }

    /**
     * The list is a claim that expires, exactly as a numbered customer list is.
     */
    public function test_a_number_answered_too_late_ticks_nothing_off(): void
    {
        $seller = $this->pairedSeller();
        $task = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');

        $this->deliver($seller, 'concluir');

        $this->travel(11)->minutes();

        TunedAgent::fake([json_encode(['intent' => 'ajuda', 'customer_name' => null])]);

        $this->deliver($seller, '1');

        $this->assertFalse($task->fresh()->done);
    }

    // ------------------------------------------------------------ the filter

    /**
     * Words the salesperson chose themselves, matching exactly one entry: closed
     * straight away, for the same reason a write typed in the grammar commits
     * without asking — nothing interpreted it, and `desfazer` is the net.
     */
    public function test_words_that_name_exactly_one_entry_close_it(): void
    {
        $seller = $this->pairedSeller();
        $proposal = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');
        $call = $this->task($seller, 'Joana Prado', 'Ligar de volta');

        TunedAgent::fake([json_encode([
            'intent' => 'concluir',
            'customer_name' => 'Marcos',
            'payload' => 'a proposta do marcos',
        ])]);

        $reply = $this->deliver($seller, 'já mandei a proposta pro marcos');

        $this->assertStringContainsString('✅ Concluída: Enviar a proposta revisada', $reply);
        $this->assertTrue($proposal->fresh()->done);
        $this->assertFalse($call->fresh()->done);
    }

    /**
     * Every term has to appear, which is the whole reason the filter is a token
     * match: two customers with a proposal each is the case a single-term match
     * would close at random.
     */
    public function test_words_that_name_more_than_one_ask_instead_of_guessing(): void
    {
        $seller = $this->pairedSeller();
        $marcos = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');
        $joana = $this->task($seller, 'Joana Prado', 'Enviar a proposta inicial');

        TunedAgent::fake([json_encode([
            'intent' => 'concluir',
            'customer_name' => null,
            'payload' => 'a proposta',
        ])]);

        $reply = $this->deliver($seller, 'já mandei a proposta');

        $this->assertStringContainsString('Responda só o número', $reply);
        $this->assertFalse($marcos->fresh()->done);
        $this->assertFalse($joana->fresh()->done);
    }

    /**
     * Somebody who typed a title is about to pick a number believing the filter
     * worked. Falling back to the whole list silently is what would make them
     * close the wrong thing.
     */
    public function test_words_that_name_nothing_say_so_before_listing(): void
    {
        $seller = $this->pairedSeller();
        $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');

        TunedAgent::fake([json_encode([
            'intent' => 'concluir',
            'customer_name' => null,
            'payload' => 'o contrato do pedro',
        ])]);

        $reply = $this->deliver($seller, 'concluí o contrato do pedro');

        $this->assertStringContainsString('Não achei nada com isso', $reply);
        $this->assertStringContainsString('Enviar a proposta revisada', $reply);
    }

    // -------------------------------------------------------------- the undo

    public function test_desfazer_puts_a_completed_entry_back_on_the_agenda(): void
    {
        $seller = $this->pairedSeller();
        $task = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');

        $this->deliver($seller, 'concluir');
        $this->deliver($seller, '1');

        $this->assertTrue($task->fresh()->done);

        $reply = $this->deliver($seller, 'desfazer');

        $this->assertStringContainsString('De volta pra sua agenda', $reply);

        // Reopened, never deleted. Sharing `Written::AGENDA_ENTRY` with a
        // creation is what would have thrown the commitment away here.
        $this->assertModelExists($task->fresh());
        $this->assertFalse($task->fresh()->done);
    }

    // ------------------------------------------------------------- the fence

    /**
     * The list is one salesperson's own, and the completion checks the entry's
     * own customer — nothing on this path resolved a customer from a name, so
     * there is no earlier ability check to inherit.
     */
    public function test_it_never_reaches_another_salespersons_entry(): void
    {
        $seller = $this->pairedSeller();
        $mine = $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');

        $colleague = User::factory()->create(['organization_id' => $seller->organization_id]);
        $theirs = $this->task($colleague, 'Joana Prado', 'Ligar de volta');

        $reply = $this->deliver($seller, 'concluir');

        $this->assertStringContainsString('Enviar a proposta revisada', $reply);
        $this->assertStringNotContainsString('Ligar de volta', $reply);

        $this->deliver($seller, '1');

        $this->assertTrue($mine->fresh()->done);
        $this->assertFalse($theirs->fresh()->done);
    }

    public function test_it_never_reaches_another_organizations_entry(): void
    {
        $seller = $this->pairedSeller();
        $this->task($seller, 'Marcos Silva', 'Enviar a proposta revisada');

        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirs = $this->task($stranger, 'Fora da organização', 'Mandar o contrato');

        Tenancy::useId($seller->organization_id);

        $reply = $this->deliver($seller, 'concluir');

        $this->assertStringNotContainsString('Mandar o contrato', $reply);

        Tenancy::useId($stranger->organization_id);
        $this->assertFalse($theirs->fresh()->done);
    }

    /**
     * One open entry with a customer, due today unless told otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function task(User $seller, string $customerName, string $title, array $attributes = []): AgendaEntry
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
            'title' => $title,
            'due_date' => now()->toDateString(),
            'source' => AgendaEntrySource::Manual,
            ...$attributes,
        ]);
    }
}
