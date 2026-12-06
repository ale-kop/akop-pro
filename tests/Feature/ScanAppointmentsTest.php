<?php

namespace Tests\Feature;

use App\Actions\Agenda\RecordPendingRequests;
use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\CustomerKind;
use App\Enums\InteractionType;
use App\Jobs\DetectPendingRequests;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Visits and meetings both sides agreed to, written by the conversation scan as
 * events, and moved or removed when a later message says so
 * (docs-and-specs/scan-appointments.md).
 *
 * Every test here is about what PHP refuses or decides, never about the model:
 * the answer is faked, so what is being defended is that a wrong answer cannot
 * put an appointment on a seller's agenda.
 */
class ScanAppointmentsTest extends TestCase
{
    use RefreshesTenantDatabase;

    /** A Tuesday, mid-afternoon. */
    private const TODAY = '2026-09-15 14:30:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY));
    }

    public function test_an_agreed_visit_becomes_an_event_on_the_day_and_hour_said(): void
    {
        [$seller, $customer, $messages] = $this->visit();

        $this->fake([[$this->appointment()]]);
        $this->read($seller, $customer);

        $event = AgendaEntry::sole();

        $this->assertSame(AgendaEntryKind::Event, $event->kind);
        $this->assertSame(AgendaEntrySource::Auto, $event->source);
        $this->assertSame('Visita para medir o galpão', $event->title);
        $this->assertSame('2026-09-16', $event->due_date->toDateString());
        $this->assertSame('09:00', $event->time());
        $this->assertTrue($event->due_quoted);
        $this->assertSame($messages[1]->id, $event->interaction_id);
        $this->assertStringContainsString('“Fechado, te espero na portaria”', $event->description);
    }

    /**
     * "Amanhã" counts from the message it is in. Proposed just before midnight
     * and agreed just after, the visit is on the morning after the proposal.
     */
    public function test_the_day_counts_from_the_message_that_said_it(): void
    {
        [$seller, $customer] = $this->seller();
        $this->outbound($customer, 'Passo aí amanhã às 16h?', Carbon::parse('2026-09-14 23:50'));
        $this->inbound($customer, 'Fechado, te espero', Carbon::parse('2026-09-15 00:10'));

        $this->fake([[$this->appointment(['when' => 'amanhã às 16h', 'quote' => 'Fechado, te espero'])]]);
        $this->read($seller, $customer);

        $this->assertSame('2026-09-15', AgendaEntry::sole()->due_date->toDateString());
    }

    public function test_an_hour_with_no_day_is_the_day_it_was_said_when_it_is_still_ahead(): void
    {
        [$seller, $customer] = $this->seller();
        $this->outbound($customer, 'Posso passar às 16:30?', now()->subHours(3));
        $this->inbound($customer, 'Pode, combinado', now()->subHours(2));

        $this->fake([[$this->appointment(['title' => 'Visita', 'when' => '16:30', 'quote' => 'Pode, combinado'])]]);
        $this->read($seller, $customer);

        $event = AgendaEntry::sole();
        $this->assertSame('2026-09-15', $event->due_date->toDateString());
        $this->assertSame('16:30', $event->time());
    }

    /**
     * @return array<string, array{0: array<int, array{0: string, 1: string, 2: string}>, 1: array<string, mixed>}>
     */
    public static function refusals(): array
    {
        return [
            'no day anybody said' => [
                [['out', 'Passo aí um dia desses?', '-3 hours'], ['in', 'Pode sim', '-2 hours']],
                ['when' => 'um dia desses', 'quote' => 'Pode sim'],
            ],
            'an hour already gone by when it was asked' => [
                [['out', 'Te ligo às 9h?', '-4 hours'], ['in', 'Pode sim', '-3 hours']],
                ['when' => 'às 9h', 'quote' => 'Pode sim'],
            ],
            'a day already over' => [
                [['out', 'Passo aí hoje às 9h?', '-7 hours'], ['in', 'Pode sim', '-6 hours']],
                ['when' => 'hoje às 9h', 'quote' => 'Pode sim'],
            ],
            'a day that went by since it was agreed' => [
                [['out', 'Passo aí segunda às 10h?', '-5 days'], ['in', 'Pode sim', '-5 days +1 hour']],
                ['when' => 'segunda às 10h', 'quote' => 'Pode sim'],
            ],
            'a day too far out to be believed' => [
                [['out', 'Passo aí 20/12 às 10h?', '-3 hours'], ['in', 'Pode sim', '-2 hours']],
                ['when' => '20/12 às 10h', 'quote' => 'Pode sim'],
            ],
            'agreeing words not in the message' => [
                [['out', 'Passo aí amanhã às 9h?', '-3 hours'], ['in', 'Vou ver e te falo', '-2 hours']],
                ['quote' => 'Fechado, te espero'],
            ],
            'agreeing words with a no against them' => [
                [['out', 'Passo aí amanhã às 9h?', '-3 hours'], ['in', 'Não, pode ser não', '-2 hours']],
                ['quote' => 'pode ser'],
            ],
            'a day no message contains' => [
                [['out', 'Passo aí essa semana?', '-3 hours'], ['in', 'Pode sim', '-2 hours']],
                ['when' => 'quinta às 10h', 'quote' => 'Pode sim'],
            ],
            'a message number that is not there' => [
                [['out', 'Passo aí amanhã às 9h?', '-3 hours'], ['in', 'Pode sim', '-2 hours']],
                ['quote' => 'Pode sim', 'message' => 9],
            ],
        ];
    }

    /**
     * @param  array<int, array{0: string, 1: string, 2: string}>  $messages
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('refusals')]
    public function test_nothing_is_written_that_php_cannot_stand_behind(array $messages, array $answer): void
    {
        [$seller, $customer] = $this->seller();

        foreach ($messages as [$direction, $text, $when]) {
            $this->message($customer, $text, now()->modify($when), $direction);
        }

        $this->fake([[$this->appointment($answer)]]);
        $this->read($seller, $customer);

        $this->assertSame(0, AgendaEntry::withTrashed()->count());
    }

    public function test_one_message_naming_several_days_gives_one_event_each(): void
    {
        [$seller, $customer] = $this->seller();
        $message = $this->inbound($customer, 'Aulas: 17/09, 24/09 e 01/10', now()->subHours(2));

        $this->fake([[
            $this->item(['title' => 'Aula', 'when' => '17/09', 'quote' => 'Aulas: 17/09, 24/09 e 01/10', 'message' => 1]),
            $this->item(['title' => 'Aula', 'when' => '24/09', 'quote' => 'Aulas: 17/09, 24/09 e 01/10', 'message' => 1]),
            $this->item(['title' => 'Aula', 'when' => '01/10', 'quote' => 'Aulas: 17/09, 24/09 e 01/10', 'message' => 1]),
        ]]);
        $this->read($seller, $customer);

        $this->assertSame(
            ['2026-09-17', '2026-09-24', '2026-10-01'],
            AgendaEntry::orderBy('due_date')->get()->map(fn ($e) => $e->due_date->toDateString())->all(),
        );
        $this->assertSame([$message->id], AgendaEntry::pluck('interaction_id')->unique()->values()->all());
    }

    public function test_the_same_sentence_read_again_writes_nothing_more(): void
    {
        [$seller, $customer] = $this->visit();

        $this->fake([[$this->appointment()], [$this->appointment()]]);
        $this->read($seller, $customer);
        $this->movesOn($customer, 'Obrigado!');
        $this->read($seller, $customer);

        $this->assertSame(1, AgendaEntry::count());
    }

    /**
     * The seller typed it first; the scan finds the slot taken. An hour on only
     * one side still matches.
     */
    public function test_a_slot_already_on_the_agenda_is_not_written_again(): void
    {
        [$seller, $customer] = $this->visit();
        $typed = $this->event($customer, '2026-09-16', null, AgendaEntrySource::Manual);

        $this->fake([[$this->appointment()]]);
        $this->read($seller, $customer);

        $this->assertSame([$typed->id], AgendaEntry::pluck('id')->all());
    }

    public function test_a_newer_message_moves_the_event(): void
    {
        [$seller, $customer] = $this->visit();

        $this->fake([[$this->appointment()], []], rescheduled: [['entry' => 'A1', 'when' => 'quinta às 10h', 'message' => 3]]);
        $this->read($seller, $customer);
        $this->movesOn($customer, 'Vou ter que mudar, pode ser quinta às 10h?');
        $this->read($seller, $customer);

        $event = AgendaEntry::sole();
        $this->assertSame('2026-09-17', $event->due_date->toDateString());
        $this->assertSame('10:00', $event->time());
        $this->assertSame($this->messages($customer)[2]->id, $event->changed_by_interaction_id);
    }

    /**
     * Moved, the original sentence still reads as tomorrow at nine. Read again,
     * it is the same agreement and must not put the old slot back.
     */
    public function test_a_moved_event_is_not_written_again_at_its_old_slot(): void
    {
        [$seller, $customer] = $this->visit();

        $this->fake(
            [[$this->appointment()], [$this->appointment()]],
            rescheduled: [['entry' => 'A1', 'when' => 'quinta às 10h', 'message' => 3]],
        );
        $this->read($seller, $customer);
        $this->movesOn($customer, 'Vou ter que mudar, pode ser quinta às 10h?');
        $this->read($seller, $customer);

        $this->assertSame(['2026-09-17'], AgendaEntry::get()->map(fn ($e) => $e->due_date->toDateString())->all());
    }

    public function test_an_hour_moved_keeps_the_day(): void
    {
        [$seller, $customer] = $this->visit();

        $this->fake([[$this->appointment()], []], rescheduled: [['entry' => 'A1', 'when' => 'às 11h', 'message' => 3]]);
        $this->read($seller, $customer);
        $this->movesOn($customer, 'Consegue às 11h em vez das 9h?');
        $this->read($seller, $customer);

        $event = AgendaEntry::sole();
        $this->assertSame('2026-09-16', $event->due_date->toDateString());
        $this->assertSame('11:00', $event->time());
    }

    public function test_a_newer_message_calling_it_off_removes_the_event_for_good(): void
    {
        [$seller, $customer] = $this->visit();

        $this->fake(
            [[$this->appointment()], [$this->appointment()]],
            cancelled: [['entry' => 'A1', 'message' => 3]],
        );
        $this->read($seller, $customer);
        $this->movesOn($customer, 'Vou precisar cancelar amanhã, viajo a trabalho');
        $this->read($seller, $customer);

        $this->assertSame(0, AgendaEntry::count());
        $this->assertSame($this->messages($customer)[2]->id, AgendaEntry::onlyTrashed()->sole()->changed_by_interaction_id);
    }

    /**
     * Calling off has to come from after the agreement. Its own message, or
     * any older one, is the model reading the agreement as a cancellation.
     */
    public function test_a_change_citing_a_message_no_newer_than_the_agreement_is_ignored(): void
    {
        [$seller, $customer] = $this->visit();

        $this->fake(
            [[$this->appointment()], []],
            rescheduled: [['entry' => 'A1', 'when' => 'amanhã às 9h', 'message' => 1]],
            cancelled: [['entry' => 'A1', 'message' => 2]],
        );
        $this->read($seller, $customer);
        $this->movesOn($customer, 'Até amanhã');
        $this->read($seller, $customer);

        $event = AgendaEntry::sole();
        $this->assertSame('2026-09-16', $event->due_date->toDateString());
        $this->assertSame('09:00', $event->time());
    }

    public function test_an_event_somebody_typed_is_never_moved_or_removed(): void
    {
        [$seller, $customer] = $this->visit();
        $typed = $this->event($customer, '2026-09-16', '09:00', AgendaEntrySource::Manual, $this->messages($customer)[1]);

        $this->fake([[]], cancelled: [['entry' => 'A1', 'message' => 3]]);
        $this->movesOn($customer, 'Vou precisar cancelar amanhã');
        $this->read($seller, $customer);

        $this->assertModelExists($typed);
        $this->assertFalse($typed->fresh()->trashed());
    }

    /**
     * The same slot booked again after a cancellation is a new booking, and is
     * written. Only the sentence that made the removed event is held back.
     */
    public function test_a_slot_booked_again_after_it_was_called_off_is_written(): void
    {
        [$seller, $customer] = $this->visit();
        $old = $this->event($customer, '2026-09-16', '09:00', AgendaEntrySource::Auto, $this->messages($customer)[1]);
        $old->delete();
        $old->forceFill(['deleted_at' => now()->subHour()])->save();

        $this->movesOn($customer, 'Deu certo, pode vir amanhã às 9h sim');
        $this->fake([[$this->appointment(['quote' => 'pode vir amanhã às 9h sim', 'message' => 3])]]);
        $this->read($seller, $customer);

        $this->assertSame(1, AgendaEntry::count());
        $this->assertSame(1, AgendaEntry::onlyTrashed()->count());
    }

    /**
     * A second sentence restating the slot, written before the event was
     * called off, is the same agreement and stays removed with it.
     */
    public function test_a_called_off_slot_is_not_brought_back_by_an_older_restatement(): void
    {
        [$seller, $customer] = $this->visit();
        $this->movesOn($customer, 'Confirmado então, amanhã às 9h');
        $old = $this->event($customer, '2026-09-16', '09:00', AgendaEntrySource::Auto, $this->messages($customer)[1]);
        $old->delete();

        $this->fake([[$this->appointment(['quote' => 'Confirmado então, amanhã às 9h', 'message' => 3])]]);
        $this->read($seller, $customer);

        $this->assertSame(0, AgendaEntry::count());
    }

    public function test_a_colleague_thread_writes_no_event(): void
    {
        [$seller, $customer] = $this->visit();
        $customer->forceFill(['kind' => CustomerKind::Colleague])->save();

        $this->fake([[$this->appointment()]]);
        $this->read($seller, $customer);

        $this->assertSame(0, AgendaEntry::withTrashed()->count());
    }

    /**
     * The model can only name an event it can tell apart from a task.
     */
    public function test_the_prompt_marks_which_agenda_rows_are_events(): void
    {
        [$seller, $customer] = $this->visit();
        $this->event($customer, '2026-09-18', '10:00', AgendaEntrySource::Auto, $this->messages($customer)[1]);

        $this->fake([[]]);
        $this->read($seller, $customer);

        TunedAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '[A1] (evento) Visita'));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A visit proposed by the seller and agreed by the customer, hours ago.
     *
     * @return array{0: User, 1: Customer, 2: array<int, Interaction>}
     */
    private function visit(): array
    {
        [$seller, $customer] = $this->seller();

        $messages = [
            $this->outbound($customer, 'Afonso, passo aí amanhã às 9h pra medir o galpão?', now()->subHours(3)),
            $this->inbound($customer, 'Fechado, te espero na portaria', now()->subHours(2)),
        ];

        return [$seller, $customer, $messages];
    }

    /**
     * @return array<int, Interaction>
     */
    private function messages(Customer $customer): array
    {
        Tenancy::useId($customer->organization_id);

        return Interaction::where('customer_id', $customer->id)->orderBy('occurred_at')->get()->all();
    }

    /**
     * A newer inbound message, past the watermark and quiet again.
     */
    private function movesOn(Customer $customer, string $text): void
    {
        $this->inbound($customer, $text, now()->subMinutes(30));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function appointment(array $overrides = []): array
    {
        return $this->item($overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(array $overrides = []): array
    {
        return [
            'title' => 'Visita para medir o galpão',
            'when' => 'amanhã às 9h',
            'quote' => 'Fechado, te espero na portaria',
            'message' => 2,
            'duplicate_of' => null,
            ...$overrides,
        ];
    }

    /**
     * The model's answers, one per pass, each a list of appointments.
     *
     * The changes ride on the second pass when there is one: they name an
     * event the first pass wrote, from a message only the second one has seen.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $readings
     * @param  array<int, array<string, mixed>>  $rescheduled
     * @param  array<int, array<string, mixed>>  $cancelled
     */
    private function fake(array $readings, array $rescheduled = [], array $cancelled = []): void
    {
        $answers = array_map(fn (array $appointments) => [
            'pending' => [],
            'promises' => [],
            'deal' => null,
            'highlights' => [],
            'resolved' => [],
            'appointments' => $appointments,
            'rescheduled' => [],
            'cancelled' => [],
        ], $readings);

        $changing = min(1, count($answers) - 1);
        $answers[$changing]['rescheduled'] = $rescheduled;
        $answers[$changing]['cancelled'] = $cancelled;

        TunedAgent::fake(array_map(fn (array $answer) => json_encode($answer), $answers));
    }

    private function read(User $seller, Customer $customer): void
    {
        Tenancy::forget();

        (new DetectPendingRequests($seller->organization_id, $customer->id))
            ->handle(app(RecordPendingRequests::class));

        Tenancy::useId($seller->organization_id);
    }

    private function event(Customer $customer, string $day, ?string $time, AgendaEntrySource $source, ?Interaction $from = null): AgendaEntry
    {
        Tenancy::useId($customer->organization_id);

        return AgendaEntry::create([
            'customer_id' => $customer->id,
            'kind' => AgendaEntryKind::Event,
            'title' => 'Visita',
            'source' => $source,
            'due_date' => $day,
            'start_time' => $time,
            'interaction_id' => $from?->id,
        ]);
    }

    /**
     * @return array{0: User, 1: Customer}
     */
    private function seller(): array
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'name' => 'Ana Souza',
        ]);

        Tenancy::useId($user->organization_id);

        $customer = Customer::create([
            'name' => 'Afonso Queiroz',
            'assigned_to' => $user->id,
            'created_by' => $user->id,
        ]);

        return [$user, $customer];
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
