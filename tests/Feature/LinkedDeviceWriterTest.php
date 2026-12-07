<?php

namespace Tests\Feature;

use App\Actions\LinkedDevice\RecordLinkedDeviceMessages;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use App\View\Components\Whatsapp\MessageLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * the direct connection's writer: the outbox rows the sidecar serves, answered and written
 * as `InteractionType::WhatsApp` rows keyed by their stanza id.
 */
class LinkedDeviceWriterTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    private const SELLER = '5520900000001';

    private const CUSTOMER = '5520987654321';

    private User $seller;

    private WhatsappLinkedDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.whatsapp.assistant.number' => '5520999999999']);
        $this->seller = User::factory()->create(['whatsapp_number' => self::SELLER, 'whatsapp_verified_at' => now()]);
        Tenancy::useId($this->seller->organization_id);
        $this->device = WhatsappLinkedDevice::create(['user_id' => $this->seller->id, 'phone' => self::SELLER, 'status' => 'connected']);
    }

    private function row(array $overrides = []): array
    {
        static $seq = 0;

        return [
            'seq' => ++$seq,
            'id' => '3EB0'.strtoupper(bin2hex(random_bytes(6))),
            'number' => self::CUSTOMER,
            'lid' => null,
            'fromMe' => false,
            'at' => 1793300000000,
            'kind' => 'text',
            'text' => 'tem orçamento?',
            'via' => 'live',
            'receivedBy' => self::SELLER,
            'receivedAt' => now()->getTimestampMs(),
            ...$overrides,
        ];
    }

    private function record(array ...$rows): array
    {
        return array_column(app(RecordLinkedDeviceMessages::class)->handle($this->device->refresh(), $rows), 'state');
    }

    public function test_a_received_message_becomes_a_whatsapp_row_on_the_right_customer(): void
    {
        $this->assertSame(['created'], $this->record($this->row(['id' => 'ABC123'])));

        $interaction = Interaction::sole();
        $customer = Customer::sole();
        $this->assertSame(self::CUSTOMER, $customer->whatsapp_number);
        $this->assertSame($this->seller->id, $customer->assigned_to);
        $this->assertSame(InteractionType::WhatsApp, $interaction->type);
        $this->assertSame('tem orçamento?', $interaction->content);
        $this->assertSame($this->seller->id, $interaction->user_id);
        $this->assertSame(['linked_device', 'in', 'ABC123'], [
            $interaction->metadata['source'], $interaction->metadata['direction'], $interaction->metadata['wa_stanza_id'],
        ]);
        // The wall clock the timestamp means, not three hours off.
        $this->assertSame('2026-10-29 15:53:20', $interaction->occurred_at->format('Y-m-d H:i:s'));
        $this->assertFalse($interaction->loggedByHand());
    }

    public function test_the_sellers_own_message_is_written_as_outgoing(): void
    {
        $this->record($this->row(['fromMe' => true, 'text' => 'mando amanhã']));

        $this->assertSame('out', Interaction::sole()->metadata['direction']);
    }

    public function test_the_same_message_twice_is_one_row(): void
    {
        $row = $this->row(['id' => 'SAME1']);

        // A redelivery, and the same message again inside a history chunk.
        $this->assertSame(['created', 'duplicate', 'duplicate'], $this->record($row, $row, [...$row, 'via' => 'history', 'seq' => $row['seq'] + 100]));
        $this->assertSame(1, Interaction::count());
    }

    public function test_a_message_is_refused_by_when_it_was_received_not_by_what_the_device_is_now(): void
    {
        $before = $this->row(['receivedAt' => now()->subMinute()->getTimestampMs()]);
        $this->device->end('us', 'member_removed');
        $after = $this->row(['receivedAt' => now()->addMinute()->getTimestampMs()]);

        $this->assertSame(['created', 'skipped:device_not_live'], $this->record($before, $after));
    }

    public function test_a_row_from_another_number_is_reported_and_written_nowhere(): void
    {
        Exceptions::fake();

        $this->assertSame(['skipped:not_this_device'], $this->record($this->row(['receivedBy' => '5520955554444'])));

        $this->assertSame(0, Interaction::count());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_lid_nobody_resolved_is_skipped_rather_than_guessed(): void
    {
        $this->assertSame(['skipped:unresolved_lid'], $this->record($this->row(['number' => null, 'lid' => '123456789012345'])));
    }

    public function test_a_colleagues_handset_is_a_thread_and_never_a_customer(): void
    {
        $colleague = User::factory()->create([
            'organization_id' => $this->seller->organization_id,
            'whatsapp_number' => self::CUSTOMER,
            'whatsapp_verified_at' => now(),
        ]);

        $this->assertSame(['created'], $this->record($this->row()));
        $this->assertSame(0, Customer::count());
        $this->assertSame($colleague->id, Customer::threadsOf($this->seller)->sole()->colleague_user_id);
    }

    public function test_the_other_spelling_of_a_known_number_lands_on_the_same_customer(): void
    {
        $this->record($this->row(['number' => self::CUSTOMER]));
        // The same line without the mobile ninth digit.
        $this->record($this->row(['number' => '552087654321']));

        $this->assertSame(1, Customer::count());
        $this->assertSame(2, Interaction::count());
    }

    public function test_the_meta_message_log_leaves_these_rows_out(): void
    {
        $this->record($this->row());

        $this->assertCount(0, MessageLog::query());
    }

    public function test_the_drain_writes_the_outbox_and_answers_for_every_row(): void
    {
        $rows = [$this->row(['id' => 'D1', 'seq' => 1]), $this->row(['id' => 'D2', 'seq' => 2, 'number' => null])];
        $acked = null;
        $this->routes = function ($method, $path, $input) use (&$rows, &$acked) {
            if (str_contains($path, '/outbox/ack')) {
                $acked = $input['results'];
                $rows = [];

                return [200, ['acked' => count($acked)]];
            }

            return match (true) {
                $path === '/fleet' => [200, ['stopped' => ['stopped' => false], 'sessions' => []]],
                str_contains($path, '/outbox') => [200, ['rows' => $rows]],
                str_contains($path, '/events') => [200, ['events' => []]],
                default => [200, ['status' => 'connected']],
            };
        };

        Log::spy();
        Tenancy::forget();
        $this->artisan('direct:drain', ['--once' => true])->assertSuccessful();

        Tenancy::useId($this->seller->organization_id);
        $this->assertSame(['D1'], Interaction::pluck('metadata')->pluck('wa_stanza_id')->all());
        $this->assertSame([['seq' => 1, 'state' => 'created'], ['seq' => 2, 'state' => 'skipped:unresolved_lid']], $acked);
        // What was not written says why, with ids and counts only.
        Log::shouldHaveReceived('info')->with('Conexão direta: linhas não gravadas', ['linked_device_id' => $this->device->id, 'states' => ['skipped:unresolved_lid' => 1]]);
    }

    /**
     * The sender writes the file name. Unanswered, this row is served again on
     * every pass and nothing behind it is ever written.
     */
    public function test_a_nul_byte_in_a_file_name_does_not_hold_up_the_queue(): void
    {
        Queue::fake();

        $this->assertSame(['created', 'created'], $this->record(
            $this->row(['kind' => 'document', 'text' => "pro\0posta.pdf", 'media' => ['mime' => "application/pdf\0", 'fileName' => "pro\0posta.pdf"]]),
            $this->row(['number' => '5520955554444', 'text' => 'cliente de verdade']),
        ));

        $document = Interaction::oldest('id')->first();
        $this->assertSame('proposta.pdf', $document->content);
        $this->assertSame('proposta.pdf', $document->metadata['media']['filename']);
        $this->assertSame('application/pdf', $document->metadata['media']['mime']);
    }

    public function test_a_row_no_column_can_hold_is_answered_and_the_next_one_is_written(): void
    {
        $this->assertSame(['skipped:malformed', 'skipped:malformed', 'skipped:malformed', 'created'], $this->record(
            $this->row(['number' => str_repeat('9', 300)]),
            $this->row(['at' => 1.8e22]),
            $this->row(['at' => 'ontem']),
            $this->row(),
        ));
    }

    public function test_a_value_the_database_refuses_is_reported_without_the_message(): void
    {
        Exceptions::fake();
        $this->refuseTheFirstRow('select ?::int', bindsTheText: true);

        $this->assertSame(['skipped:unwritable', 'created'], $this->record($this->row(['text' => 'segredo do cliente']), $this->row()));

        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), '22P02')
            && ! str_contains($e->getMessage(), 'segredo') && $e->getPrevious() === null);
    }

    /** A deadlock or an outage says nothing about the row: acknowledged, the message would be lost. */
    public function test_a_failure_that_is_not_the_rows_leaves_the_batch_to_be_read_again(): void
    {
        $this->refuseTheFirstRow("DO $$ BEGIN RAISE EXCEPTION 'deadlock' USING ERRCODE = '40P01'; END $$");

        $this->expectException(QueryException::class);
        $this->record($this->row());
    }

    /** A real refusal from PostgreSQL, inside the first row's write and nobody else's. */
    private function refuseTheFirstRow(string $sql, bool $bindsTheText = false): void
    {
        $refused = false;
        Interaction::creating(function (Interaction $interaction) use (&$refused, $sql, $bindsTheText) {
            if (! $refused) {
                $refused = true;
                DB::statement($sql, $bindsTheText ? [$interaction->content] : []);
            }
        });
    }

    public function test_the_customer_is_named_as_the_contact_calls_themselves(): void
    {
        $this->record($this->row(['pushName' => '  Carlos Obra ']));
        $this->assertSame('Carlos Obra', Customer::sole()->name);
    }

    public function test_a_number_standing_in_for_a_name_is_replaced_when_one_arrives(): void
    {
        $this->record($this->row());
        $this->assertSame('+'.self::CUSTOMER, Customer::sole()->name);

        $this->record($this->row(['pushName' => 'Carlos Obra']));
        $this->assertSame('Carlos Obra', Customer::sole()->name);
    }
}
