<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "O que eu tenho amanhã?"
 *
 * The agenda answered one window for its whole life — the week — so every
 * phrasing came back with the same list and a question about tomorrow was
 * answered with next Sunday. The window is read in PHP from the words the
 * salesperson typed; no model resolves a day anywhere on this path.
 */
class AssistantAgendaTest extends TestCase
{
    use DrivesTheAssistant, RefreshesTenantDatabase;

    /** A Wednesday. */
    private const TODAY = '2026-09-09 10:00:00';

    public function test_it_answers_the_day_that_was_asked_for(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');

        $this->event($customer, 'Reunião de alinhamento', '2026-09-10');
        $this->event($customer, 'Visita à fábrica', '2026-09-11');
        $this->task($customer, 'Mandar a proposta', '2026-09-08');

        $reply = $this->askAgenda($seller, 'o que eu tenho amanhã?', 'amanhã');

        $this->assertStringContainsString('Amanhã — 10/09 (qui)', $reply);
        $this->assertStringContainsString('Reunião de alinhamento', $reply);
        $this->assertStringNotContainsString('Visita à fábrica', $reply);

        // An unfinished task carries past its day and an event does not — the
        // model's own rule, and the reason yesterday's proposal is still here
        // while Friday's visit is not.
        $this->assertStringContainsString('Mandar a proposta', $reply);
    }

    public function test_a_question_with_no_day_in_it_still_answers_the_week(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');

        $this->event($customer, 'Reunião de alinhamento', '2026-09-10');
        $this->event($customer, 'Visita à fábrica', '2026-09-11');

        $reply = $this->askAgenda($seller, 'o que eu preciso fazer essa semana', null);

        $this->assertStringContainsString('Sua semana', $reply);
        $this->assertStringContainsString('Reunião de alinhamento', $reply);
        $this->assertStringContainsString('Visita à fábrica', $reply);
    }

    /**
     * The fallback is the behaviour that existed before, and the heading is
     * what keeps it from being silent: a phrase nothing recognised produces a
     * list that says which window it is, rather than a shorter list that looks
     * like an answer to the question asked.
     */
    public function test_a_phrase_nothing_recognises_answers_the_week_and_says_so(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');

        $this->event($customer, 'Reunião de alinhamento', '2026-09-10');

        $reply = $this->askAgenda($seller, 'o que eu tenho pro fim do trimestre?', 'fim do trimestre');

        $this->assertStringContainsString('Sua semana', $reply);
        $this->assertStringContainsString('Reunião de alinhamento', $reply);
    }

    /**
     * A capped list that does not say it is capped reads as a light week.
     */
    public function test_the_reply_says_how_many_did_not_fit(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');

        foreach (range(1, 7) as $n) {
            $this->task($customer, "Tarefa {$n}", '2026-09-10');
        }

        $reply = $this->askAgenda($seller, 'minha semana', null);

        $this->assertStringContainsString('…e mais 2', $reply);
    }

    public function test_an_empty_day_says_so_under_that_days_heading(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Aurélio Pinto');

        $this->event($customer, 'Visita à fábrica', '2026-09-11');

        $reply = $this->askAgenda($seller, 'tenho alguma coisa amanhã?', 'amanhã');

        $this->assertStringContainsString('Amanhã — 10/09 (qui)', $reply);
        $this->assertStringContainsString('nada marcado', $reply);
    }

    private function askAgenda(User $seller, string $message, ?string $phrase): string
    {
        TunedAgent::fake([json_encode([
            'intent' => 'agenda', 'customer_name' => null, 'payload' => $phrase,
        ])]);

        return $this->deliver($seller, $message);
    }

    private function event(Customer $customer, string $title, string $due): AgendaEntry
    {
        return $this->entry($customer, $title, $due, AgendaEntryKind::Event);
    }

    private function task(Customer $customer, string $title, string $due): AgendaEntry
    {
        return $this->entry($customer, $title, $due, AgendaEntryKind::Task);
    }

    private function entry(Customer $customer, string $title, string $due, AgendaEntryKind $kind): AgendaEntry
    {
        return AgendaEntry::create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'created_by' => $customer->assigned_to,
            'title' => $title,
            'kind' => $kind,
            'source' => AgendaEntrySource::Manual,
            'due_date' => $due,
            'done' => false,
        ]);
    }
}
