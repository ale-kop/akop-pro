<?php

namespace Tests\Feature;

use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Jobs\NotifyFailedMessage;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const SECRET = 'app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.app_secret', self::SECRET);
        config()->set('services.whatsapp.webhook_verify_token', 'token-de-verificacao');

        // RecordWhatsAppEvent::handle() now queues a conversation-insight
        // regeneration for every customer it touches. QUEUE_CONNECTION is
        // `sync` in tests, so without this every test in this file would run
        // that job — and a real (unfaked) AI call — inline.
        Queue::fake();
    }

    public function test_it_echoes_the_challenge_when_the_verify_token_matches(): void
    {
        $response = $this->get(route('whatsapp.webhook.verify', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'token-de-verificacao',
            'hub.challenge' => '1234567890',
        ]));

        $response->assertOk();
        $this->assertSame('1234567890', $response->getContent());
    }

    public function test_it_rejects_a_wrong_verify_token(): void
    {
        $this->get(route('whatsapp.webhook.verify', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'errado',
            'hub.challenge' => '1234567890',
        ]))->assertForbidden();
    }

    public function test_it_rejects_a_payload_with_an_invalid_signature(): void
    {
        Queue::fake();

        $this->call('POST', route('whatsapp.webhook.receive'), [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256=deadbeef',
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['entry' => []]))->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_it_queues_a_signed_payload(): void
    {
        Queue::fake();

        $this->postWebhook(['entry' => []])->assertOk();

        Queue::assertPushed(ProcessWhatsAppWebhook::class);
    }

    public function test_it_records_an_incoming_message_and_creates_the_customer(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        // The job returns the connection with no tenant (see the test at the end
        // of the class); under RLS, reading what it wrote requires entering the
        // organization — not even `withoutGlobalScopes()` gets past the policy.
        Tenancy::useId($account->organization_id);

        $customer = Customer::firstWhere('whatsapp_number', '5520988880001');

        $this->assertModelExists($customer);
        $this->assertSame('Maria Souza', $customer->name);
        $this->assertSame($account->organization_id, $customer->organization_id);

        $interaction = Interaction::first();

        $this->assertSame(InteractionType::WhatsApp, $interaction->type);
        $this->assertSame('Oi, quero saber do plano', $interaction->content);
        $this->assertSame('in', $interaction->metadata['direction']);

        // With several salespeople in the organization, the timeline has to say
        // whose conversation it is: the owner of the WABA that received it.
        $this->assertSame($account->user_id, $interaction->user_id);
    }

    /**
     * The sender's phone chooses these values. PostgreSQL refuses a NUL in the
     * file name and cuts a text at one, and Meta never sends the payload again.
     */
    public function test_a_nul_byte_costs_neither_the_message_nor_the_ones_after_it(): void
    {
        $account = $this->account();

        $this->process($this->batch([
            ['type' => 'document', 'document' => ['id' => 'MEDIA', 'filename' => "contra\0to.pdf", 'mime_type' => 'application/pdf']],
            ['type' => 'text', 'text' => ['body' => "Bom\0 dia"]],
            ['type' => 'text', 'text' => ['body' => 'Tem desconto?']],
        ], name: "Ma\0ria"));

        Tenancy::useId($account->organization_id);

        $this->assertSame(['contrato.pdf', 'Bom dia', 'Tem desconto?'], Interaction::orderBy('id')->pluck('content')->all());
        $this->assertSame('Maria', Customer::orderBy('id')->first()->name);
    }

    public function test_a_name_longer_than_the_column_is_cut(): void
    {
        $account = $this->account();

        $this->process($this->batch([['type' => 'text', 'text' => ['body' => 'Oi']]], name: str_repeat('ã', 300)));

        Tenancy::useId($account->organization_id);

        $this->assertSame(str_repeat('ã', 255), Customer::sole()->name);
        $this->assertSame('Oi', Interaction::sole()->content);
    }

    /**
     * Whatever else PostgreSQL refuses: that message is lost and reported, with
     * none of its words, and the next customer's is written.
     */
    public function test_a_message_the_database_refuses_does_not_take_the_others(): void
    {
        Exceptions::fake();

        $account = $this->account();

        $this->process($this->batch([
            ['type' => 'text', 'text' => ['body' => 'palavras do cliente'], 'timestamp' => '99999999999999'],
            ['type' => 'text', 'text' => ['body' => 'Tem desconto?']],
        ]));

        Tenancy::useId($account->organization_id);

        $this->assertSame(['Tem desconto?'], Interaction::pluck('content')->all());
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), "WhatsApp account {$account->id}")
            && ! str_contains($e->getMessage(), 'palavras'));
    }

    /**
     * A database that is down says nothing about the message: the job has to
     * fail, or its retry would never happen.
     */
    public function test_any_other_database_error_still_fails_the_job(): void
    {
        $this->account();

        Interaction::creating(fn () => throw new QueryException('pgsql', 'insert', [], new RuntimeException('connection lost')));

        $this->expectException(QueryException::class);

        try {
            $this->process($this->batch([['type' => 'text', 'text' => ['body' => 'Oi']]]));
        } finally {
            Interaction::flushEventListeners();
            Interaction::clearBootedModels();
        }
    }

    /**
     * Meta sends a Unix timestamp, and `Carbon::createFromTimestamp()` builds it
     * in UTC no matter what `config('app.timezone')` says — unlike `now()`. Every
     * `timestamp` column here is naive, so a UTC clock value written in comes
     * back read as America/Sao_Paulo: the whole timeline three hours in the
     * future, on every message.
     */
    public function test_it_stores_the_message_time_in_the_apps_timezone(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        Tenancy::useId($account->organization_id);

        // 1750000000 is 12:06:40 in São Paulo and 15:06:40 in UTC.
        $this->assertSame(
            '2025-06-15 12:06:40',
            Interaction::first()->occurred_at->format('Y-m-d H:i:s'),
        );
    }

    /**
     * The conversation-insight panel has no manual button anymore — every
     * customer touched by a new interaction gets a rolling re-read queued
     * automatically instead.
     */
    public function test_it_queues_a_conversation_insight_regeneration_for_the_touched_customer(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        Tenancy::useId($account->organization_id);

        $customer = Customer::firstWhere('whatsapp_number', '5520988880001');

        Queue::assertPushed(
            AnalyzeConversationHistory::class,
            fn ($job) => $job->organizationId === $account->organization_id
                && $job->insightId === ConversationInsight::firstWhere('customer_id', $customer->id)->id,
        );
    }

    /**
     * A status receipt touches no Interaction and carries no new message
     * content — it must not trigger a regeneration on its own.
     */
    public function test_a_status_receipt_alone_does_not_queue_a_conversation_insight_regeneration(): void
    {
        $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('delivered'));

        Queue::assertNotPushed(AnalyzeConversationHistory::class);
    }

    /**
     * `token_expires_at` cannot see the connection dropping from the app not
     * being reopened on the phone every ≤14 days — `last_event_at` is the
     * sign-of-life check that catches it instead, and it has to move on any
     * webhook change, not only an inbound message.
     */
    public function test_it_touches_the_numbers_last_event_at_on_every_change(): void
    {
        $account = $this->account();

        Tenancy::useId($account->organization_id);
        WhatsappNumber::withoutGlobalScopes()
            ->where('phone_number_id', '2222')
            ->update(['last_event_at' => now()->subDays(20)]);
        Tenancy::forget();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        Tenancy::useId($account->organization_id);

        $this->assertTrue(
            WhatsappNumber::firstWhere('phone_number_id', '2222')->last_event_at->isToday(),
        );
    }

    public function test_it_does_not_duplicate_a_redelivered_message(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());
        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame(1, Interaction::count());
        $this->assertSame(1, Customer::count());
    }

    public function test_it_records_a_message_echoed_from_the_phone_app(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());

        Tenancy::useId($account->organization_id);

        $interaction = Interaction::first();

        $this->assertSame('Claro, te mando agora', $interaction->content);
        $this->assertSame('out', $interaction->metadata['direction']);
        $this->assertSame($account->user_id, $interaction->user_id);
    }

    /**
     * Without the receipt, a message refused by Meta sits in the timeline looking
     * exactly like a delivered one — the salesperson thinks they replied.
     */
    public function test_it_records_the_delivery_status_of_a_sent_message(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('delivered'));

        Tenancy::useId($account->organization_id);

        $interaction = Interaction::firstWhere('metadata->wa_message_id', 'wamid.ECHO');

        $this->assertSame('delivered', $interaction->metadata['wa_status']);
        $this->assertNull($interaction->metadata['wa_error']);
    }

    public function test_it_records_why_a_message_failed(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('failed', [
            ['title' => 'Message failed to send because more than 24 hours have passed'],
        ]));

        Tenancy::useId($account->organization_id);

        $metadata = Interaction::firstWhere('metadata->wa_message_id', 'wamid.ECHO')->metadata;

        $this->assertSame('failed', $metadata['wa_status']);
        $this->assertStringContainsString('24 hours', $metadata['wa_error']);

        // The receipt creates no new row and does not touch what was already stored.
        $this->assertSame(1, Interaction::count());
        $this->assertSame('out', $metadata['direction']);
    }

    /**
     * A failed receipt is the one delivery state worth interrupting somebody
     * for: on the salesperson's phone it looks exactly like a message that
     * went out, so nothing tells them the customer never got it.
     *
     * Dispatched, never sent inline — Meta expects its 200 within seconds and
     * this ends in a Graph call of its own.
     */
    public function test_a_failed_receipt_queues_a_warning_to_the_salesperson(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('failed', [
            ['title' => 'Message failed to send because more than 24 hours have passed'],
        ]));

        Tenancy::useId($account->organization_id);

        $interaction = Interaction::firstWhere('metadata->wa_message_id', 'wamid.ECHO');

        Queue::assertPushed(
            NotifyFailedMessage::class,
            fn ($job) => $job->organizationId === $account->organization_id
                && $job->interactionId === $interaction->id,
        );
    }

    /**
     * Meta redelivers anything it does not get a 200 for. The rank guard in
     * recordStatuses() already rejects the repeat, and the warning has to be
     * collected inside that guard — otherwise a redelivered receipt warns the
     * salesperson a second time about a failure they already know about.
     */
    public function test_a_redelivered_failure_does_not_warn_twice(): void
    {
        $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('failed'));
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('failed'));

        Queue::assertPushed(NotifyFailedMessage::class, 1);
    }

    /**
     * Everything short of `failed` is a normal step towards delivery.
     */
    public function test_a_healthy_receipt_warns_nobody(): void
    {
        $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('delivered'));
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('read'));

        Queue::assertNotPushed(NotifyFailedMessage::class);
    }

    /**
     * Meta does not guarantee webhook delivery order: a late 'sent' must not
     * erase a 'read' that already arrived, and nothing erases a 'failed'.
     */
    public function test_it_does_not_regress_a_status_that_arrives_out_of_order(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('read'));
        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('sent'));

        Tenancy::useId($account->organization_id);

        $this->assertSame(
            'read',
            Interaction::firstWhere('metadata->wa_message_id', 'wamid.ECHO')->metadata['wa_status'],
        );
    }

    /**
     * The receipt can arrive before the message echo — that is no reason to break
     * processing for the rest of the batch.
     */
    public function test_it_ignores_a_status_for_a_message_it_never_saw(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->statusPayload('delivered'));

        Tenancy::useId($account->organization_id);

        $this->assertSame(0, Interaction::count());
    }

    public function test_it_creates_customers_from_the_contact_state_sync(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle([
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'smb_app_state_sync',
                    'value' => [
                        'state_sync' => [[
                            'type' => 'contact',
                            'contact' => [
                                'full_name' => 'João Lima',
                                'phone_number' => '+55 20 99999-0000',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ]);

        Tenancy::useId($account->organization_id);

        $this->assertSame('João Lima', Customer::first()->name);
    }

    public function test_contact_sync_and_messages_share_one_customer_across_brazilian_spelling_variants(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle([
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'smb_app_state_sync',
                    'value' => [
                        'state_sync' => [[
                            'type' => 'contact',
                            'contact' => [
                                'full_name' => 'João Lima',
                                'phone_number' => '+55 20 8888-0001',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ]);

        Tenancy::useId($account->organization_id);

        $customer = Customer::first();

        $this->assertSame('552088880001', $customer->whatsapp_number);

        Tenancy::forget();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload(from: '5520988880001'));

        Tenancy::useId($account->organization_id);

        $this->assertSame(1, Customer::count());
        $this->assertSame($customer->id, Customer::first()->id);
    }

    /**
     * A customer born from a conversation has an owner, and it is the
     * salesperson whose number handled the message.
     *
     * The column was left null for the life of the app and the bug had **no
     * symptom of its own**, because it was an absence everywhere at once:
     * `User::customers()`, the dashboard kanban,
     * `DashboardOverviewService::needsFollowUp()`, the calendar's "Minhas" and
     * `ScanPendingRequests` all filter on `assigned_to`, and nothing ever wrote
     * it. What kept it hidden is that seeded demo customers *are* assigned — so
     * every one of those screens had rows on it and none of them had anybody
     * real. It took the pending-request sweep reporting zero candidates against
     * nine live conversations in production to surface it.
     *
     * Asserted here rather than left to the screens, because every one of them
     * reads the column and not one of them writes it.
     */
    public function test_a_customer_created_by_the_webhook_is_assigned_to_the_numbers_owner(): void
    {
        $account = $this->account();

        Tenancy::forget();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload(from: '5520988880001'));

        Tenancy::useId($account->organization_id);

        $customer = Customer::where('whatsapp_number', '5520988880001')->sole();

        $this->assertSame($account->user_id, $customer->assigned_to);
        $this->assertSame($account->user_id, $customer->created_by);

        // The point of the column, said in the terms the rest of the app reads
        // it in: the salesperson has to actually find them.
        $this->assertTrue(
            User::find($account->user_id)->customers()->whereKey($customer->id)->exists(),
        );
    }

    /**
     * The pair the exact-match lookup left behind before it started reading both
     * spellings: two records for one line, each holding half the conversation.
     * Widening the lookup makes both of them match, and an unordered `first()`
     * would answer with whichever the plan reached first — so the timeline would
     * move between the two records instead of staying wrong in one place. The
     * oldest wins, which is also the row the other has to be merged into.
     */
    public function test_a_line_already_split_across_two_records_lands_on_the_older_one(): void
    {
        $account = $this->account();

        Tenancy::useId($account->organization_id);

        $older = Customer::create([
            'created_by' => $account->user_id,
            'name' => 'Maria Souza',
            'whatsapp_number' => '552088880001',
            'phone' => '552088880001',
        ]);

        $newer = Customer::create([
            'created_by' => $account->user_id,
            'name' => 'Maria Souza',
            'whatsapp_number' => '5520988880001',
            'phone' => '5520988880001',
        ]);

        Tenancy::forget();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload(from: '5520988880001'));

        Tenancy::useId($account->organization_id);

        $this->assertSame(2, Customer::count());
        $this->assertSame($older->id, Interaction::firstWhere('metadata->wa_message_id', 'wamid.IN')->customer_id);
        $this->assertSame(0, $newer->interactions()->count());
    }

    public function test_it_backfills_a_lazy_number_display_phone_number_from_later_metadata(): void
    {
        $account = $this->account(phoneNumberId: '3333');

        app(RecordWhatsAppEvent::class)->handle([
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '2222'],
                        'statuses' => [[
                            'id' => 'wamid.UNKNOWN',
                            'status' => 'sent',
                            'timestamp' => '1750000001',
                            'recipient_id' => '5520988880001',
                        ]],
                    ],
                ]],
            ]],
        ]);

        Tenancy::useId($account->organization_id);

        $this->assertNull(WhatsappNumber::firstWhere('phone_number_id', '2222')->display_phone_number);

        Tenancy::forget();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame('+55 20 90000-2222', WhatsappNumber::firstWhere('phone_number_id', '2222')->display_phone_number);
    }

    /**
     * The same field reports contacts erased from the phone, and the only thing
     * separating them from additions is `action`. Acting on a removal would
     * re-create — or rename back — precisely the record the salesperson deleted.
     */
    public function test_it_ignores_a_contact_removed_from_the_phone(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle([
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'smb_app_state_sync',
                    'value' => [
                        'state_sync' => [[
                            'type' => 'contact',
                            'action' => 'remove',
                            'contact' => [
                                'full_name' => 'João Lima',
                                'phone_number' => '+55 20 99999-0000',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ]);

        Tenancy::useId($account->organization_id);

        $this->assertSame(0, Customer::count());
    }

    /**
     * The history imported during the Coexistence onboarding carries neither
     * `contacts` nor `from_me`: the customer is the thread id and the direction
     * comes from comparing against the business number.
     */
    public function test_it_records_the_imported_history_of_both_sides(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->historyPayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame(1, Customer::count());
        $this->assertSame('5520988880001', Customer::first()->whatsapp_number);

        $received = Interaction::firstWhere('metadata->wa_message_id', 'wamid.HIST.IN');
        $sent = Interaction::firstWhere('metadata->wa_message_id', 'wamid.HIST.OUT');

        $this->assertSame('in', $received->metadata['direction']);
        $this->assertSame('Bom dia, ainda tem o modelo azul?', $received->content);

        $this->assertSame('out', $sent->metadata['direction']);
        $this->assertSame(InteractionType::WhatsApp, $sent->type);
    }

    /**
     * Meta sends the state in upper case in the history and in lower case in the
     * live receipt. The timeline reads through the enum, which only knows lower
     * case.
     */
    public function test_it_normalizes_the_status_that_comes_inside_the_history(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->historyPayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame(
            'read',
            Interaction::firstWhere('metadata->wa_message_id', 'wamid.HIST.OUT')->metadata['wa_status'],
        );
    }

    /**
     * The history arrives in chunks and Meta redelivers the whole chunk when it
     * gets no 200 — without deduplication, reimporting would duplicate the
     * timeline.
     */
    public function test_it_does_not_duplicate_a_redelivered_history_chunk(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->historyPayload());
        app(RecordWhatsAppEvent::class)->handle($this->historyPayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame(2, Interaction::count());
        $this->assertSame(1, Customer::count());
    }

    public function test_it_ignores_events_for_an_unknown_waba(): void
    {
        $account = $this->account();

        $payload = $this->messagePayload();
        $payload['entry'][0]['id'] = '9999';

        app(RecordWhatsAppEvent::class)->handle($payload);

        Tenancy::useId($account->organization_id);

        $this->assertSame(0, Interaction::count());
    }

    public function test_it_records_each_waba_under_its_own_organization(): void
    {
        $first = $this->account();
        $second = $this->account('3333', 'outra', '6666');

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        $payload = $this->messagePayload('6666');
        $payload['entry'][0]['id'] = '3333';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['id'] = 'wamid.IN2';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['from'] = '5520988880002';
        $payload['entry'][0]['changes'][0]['value']['contacts'][0]['wa_id'] = '5520988880002';

        app(RecordWhatsAppEvent::class)->handle($payload);

        // One organization at a time: each sees its own customer and nothing from
        // the other side — the separation is the policy, not the global scope.
        Tenancy::useId($first->organization_id);

        $this->assertSame(
            $first->organization_id,
            Customer::firstWhere('whatsapp_number', '5520988880001')->organization_id,
        );
        $this->assertNull(Customer::firstWhere('whatsapp_number', '5520988880002'));

        Tenancy::useId($second->organization_id);

        $this->assertSame(
            $second->organization_id,
            Customer::firstWhere('whatsapp_number', '5520988880002')->organization_id,
        );
        $this->assertNull(Customer::firstWhere('whatsapp_number', '5520988880001'));
    }

    /**
     * The case that motivated the numbers table: a corporate WABA with one number
     * per salesperson. Both events arrive through the same entry.id and only
     * metadata.phone_number_id tells whose conversation it is.
     */
    public function test_it_attributes_each_conversation_to_the_owner_of_the_receiving_number(): void
    {
        $account = $this->account();

        $second = User::factory()->create(['organization_id' => $account->organization_id]);
        $this->number($account, '4444', $second);

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        $payload = $this->messagePayload('4444');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['id'] = 'wamid.IN2';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['from'] = '5520988880002';
        $payload['entry'][0]['changes'][0]['value']['contacts'][0]['wa_id'] = '5520988880002';

        app(RecordWhatsAppEvent::class)->handle($payload);

        Tenancy::useId($account->organization_id);

        $first = Interaction::firstWhere('metadata->wa_message_id', 'wamid.IN');
        $other = Interaction::firstWhere('metadata->wa_message_id', 'wamid.IN2');

        $this->assertSame($account->user_id, $first->user_id);
        $this->assertSame($second->id, $other->user_id);

        // The number stays in the event too: it traces the conversation even if
        // the whatsapp_numbers row disappears later.
        $this->assertSame('2222', $first->metadata['wa_phone_number_id']);
        $this->assertSame('4444', $other->metadata['wa_phone_number_id']);
    }

    /**
     * A number can be added to the WABA after the connection — the webhook is the
     * first news of it.
     */
    public function test_it_registers_a_number_that_appears_after_the_connection(): void
    {
        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload('5555'));

        Tenancy::useId($account->organization_id);

        $number = WhatsappNumber::firstWhere('phone_number_id', '5555');

        $this->assertModelExists($number);
        $this->assertSame($account->id, $number->whatsapp_account_id);
        $this->assertSame($account->organization_id, $number->organization_id);
        $this->assertNull($number->user_id);

        // No owner yet, so the message has none either — not the WABA's
        // connector, whose handset it is not. Its words are read by nobody
        // (`Interaction::textVisibleTo()`) until the holder pairs the phone.
        $this->assertNull(Interaction::first()->user_id);

        // The customer still has somebody to answer for it: assignment keeps the
        // connector fallback, because a customer is the whole team's record.
        $this->assertSame($account->user_id, Customer::first()->assigned_to);
    }

    /**
     * The same answer `ConnectWhatsappAccount::syncNumbers()` gives: a number
     * the webhook is the first to hear of belongs to the member whose login
     * handset it is.
     */
    public function test_a_number_that_appears_later_goes_to_the_member_whose_handset_it_is(): void
    {
        $account = $this->account();
        $holder = User::factory()->create([
            'organization_id' => $account->organization_id,
            'whatsapp_number' => '5520900005555',
            'whatsapp_verified_at' => now(),
        ]);

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload('5555'));

        Tenancy::useId($account->organization_id);

        $this->assertSame($holder->id, WhatsappNumber::firstWhere('phone_number_id', '5555')->user_id);
        $this->assertSame($holder->id, Interaction::first()->user_id);
    }

    /**
     * `phone_number_id` is unique across the whole database. An event must not
     * drag a number that already belongs to another organization into this one.
     */
    public function test_it_does_not_take_over_a_number_owned_by_another_organization(): void
    {
        $account = $this->account();
        $foreign = $this->account('3333', 'outra', '7777');

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload('7777'));

        Tenancy::useId($account->organization_id);

        // The number stays invisible from here, and the interaction was recorded
        // in the organization of whoever received the event — with no line, so
        // with no owner to read it.
        $this->assertNull(WhatsappNumber::firstWhere('phone_number_id', '7777'));
        $this->assertNull(Interaction::first()->user_id);

        Tenancy::useId($foreign->organization_id);

        $this->assertSame(
            $foreign->organization_id,
            WhatsappNumber::firstWhere('phone_number_id', '7777')->organization_id,
        );
        $this->assertSame(1, WhatsappNumber::where('phone_number_id', '7777')->count());
    }

    /**
     * With no line there is nobody whose handset it came through, so the
     * message has no owner — and the customer still gets the connector.
     */
    public function test_a_message_with_no_number_has_no_owner_and_its_customer_falls_back_to_the_connector(): void
    {
        $account = $this->account();

        $payload = $this->messagePayload();
        unset($payload['entry'][0]['changes'][0]['value']['metadata']);

        app(RecordWhatsAppEvent::class)->handle($payload);

        Tenancy::useId($account->organization_id);

        $interaction = Interaction::first();

        $this->assertNull($interaction->user_id);
        $this->assertNull($interaction->metadata['wa_phone_number_id']);
        $this->assertSame($account->user_id, Customer::first()->assigned_to);
    }

    /**
     * The worker is long-lived: if the tenant survived the job, the next one
     * would write into the wrong organization.
     */
    public function test_it_leaves_no_tenant_behind_after_processing(): void
    {
        $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        $this->assertNull(Tenancy::current());
    }

    // ------------------------------------- numbers that are never a customer's

    /**
     * The hole `ProcessWhatsAppWebhook`'s split structurally cannot cover.
     *
     * That split asks whose WABA an event is on, which correctly separates a
     * salesperson writing to AKOP Pro from a customer conversation. It cannot
     * see this: the salesperson types to AKOP Pro's number **from the phone
     * connected to their own WABA**, Coexistence echoes the message back on
     * their WABA, and `entry.id` is legitimately theirs. AKOP Pro's own number
     * then became a customer in their pipeline.
     *
     * The tell, when this shipped broken, was which number appeared: the *bot's*
     * rather than the salesperson's, which is what points at the echo rather
     * than at a misconfigured WABA id.
     *
     * @param  string  $spelling  how Meta happened to write our number this time
     */
    #[DataProvider('assistantNumberSpellings')]
    public function test_the_assistants_own_number_never_becomes_a_customer(string $spelling): void
    {
        config()->set('services.whatsapp.assistant.number', '5520981234567');

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload(to: $spelling));

        Tenancy::useId($account->organization_id);

        $this->assertNull(Customer::firstWhere('whatsapp_number', $spelling));
        $this->assertSame(0, Interaction::count());
    }

    /**
     * Meta's `wa_id` is not reliably the number a person would dial: the same
     * Brazilian line comes back with and without its ninth digit. A guard
     * written with `===` would pass a test using the spelling the developer
     * typed and do nothing at all against the other one.
     *
     * @return array<string, array{0: string}>
     */
    public static function assistantNumberSpellings(): array
    {
        return [
            'as configured' => ['5520981234567'],
            'without the ninth digit' => ['552081234567'],
        ];
    }

    /**
     * The other direction: the assistant answering a command is echoed onto the
     * salesperson's WABA as an inbound message from our number.
     */
    public function test_the_assistants_reply_does_not_become_a_customer_either(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520981234567');

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload(from: '5520981234567'));

        Tenancy::useId($account->organization_id);

        $this->assertNull(Customer::firstWhere('whatsapp_number', '5520981234567'));
        $this->assertSame(0, Interaction::count());
    }

    /**
     * The import is what makes this loud rather than cosmetic: without the
     * guard, the salesperson's entire conversation with the bot is pulled into
     * their own pipeline as a customer's history, and an AI insight is queued
     * over it.
     */
    public function test_the_conversation_with_the_assistant_is_not_imported_as_history(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520981234567');

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->historyPayload(threadId: '5520981234567'));

        Tenancy::useId($account->organization_id);

        $this->assertNull(Customer::firstWhere('whatsapp_number', '5520981234567'));
        $this->assertSame(0, Interaction::count());
    }

    /**
     * The guard is a number comparison, and a number comparison that is too
     * eager drops real conversations silently — a worse failure than the one
     * being fixed, because nothing appears at all.
     */
    public function test_a_real_customer_is_still_recorded_with_the_guard_in_place(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520981234567');

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->echoPayload());

        Tenancy::useId($account->organization_id);

        $this->assertModelExists(Customer::firstWhere('whatsapp_number', '5520988880001'));
        $this->assertSame(1, Interaction::count());
    }

    /**
     * A colleague is not a lead: the handset a salesperson paired with the
     * assistant reaches the team's business number like anybody else, and the
     * conversation is filed as the account holder's colleague thread.
     */
    public function test_a_teammates_paired_handset_never_becomes_a_customer(): void
    {
        $account = $this->account();

        $colleague = User::factory()->create([
            'organization_id' => $account->organization_id,
            'whatsapp_number' => '5520991112222',
            'whatsapp_verified_at' => now(),
        ]);

        // The spelling Meta happened to send, not the one that was paired.
        app(RecordWhatsAppEvent::class)->handle($this->messagePayload(from: '552091112222'));

        Tenancy::useId($account->organization_id);

        $this->assertNull(Customer::firstWhere('whatsapp_number', '552091112222'));
        $thread = Customer::threadsOf($account->user)->sole();
        $this->assertSame($colleague->id, $thread->colleague_user_id);
        $this->assertSame($thread->id, Interaction::sole()->customer_id);
    }

    /**
     * Two numbers of the same WABA talking to each other — the usual way this
     * happens is a salesperson testing from one handset to the other.
     */
    public function test_another_number_of_the_organization_never_becomes_a_customer(): void
    {
        $account = $this->account();
        $this->number($account, '3333');

        // `number()` writes it the way Meta does, formatted: "+55 20 90000-3333".
        app(RecordWhatsAppEvent::class)->handle($this->messagePayload(from: '5520900003333'));

        Tenancy::useId($account->organization_id);

        $this->assertNull(Customer::firstWhere('whatsapp_number', '5520900003333'));
        $this->assertSame(0, Interaction::count());
    }

    /**
     * The mirror of the two above, and the failure they could cause: a guard
     * that reads `users` across tenants would decide a real customer here is a
     * salesperson somewhere else and drop the conversation with no error.
     */
    public function test_a_customer_who_sells_at_another_company_is_still_recorded(): void
    {
        $account = $this->account();

        User::factory()->create([
            'organization_id' => Organization::factory()->create(['slug' => 'outra-empresa']),
            'whatsapp_number' => '5520988880001',
            'whatsapp_verified_at' => now(),
        ]);

        app(RecordWhatsAppEvent::class)->handle($this->messagePayload());

        Tenancy::useId($account->organization_id);

        $this->assertModelExists(Customer::firstWhere('whatsapp_number', '5520988880001'));
        $this->assertSame(1, Interaction::count());
    }

    private function process(array $payload): void
    {
        (new ProcessWhatsAppWebhook($payload))->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));
    }

    /**
     * Several messages in one delivery, each from a different customer.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    private function batch(array $messages, string $name = 'Maria Souza'): array
    {
        $payload = $this->messagePayload();
        $value = &$payload['entry'][0]['changes'][0]['value'];
        $value['contacts'] = [];
        $value['messages'] = [];

        foreach ($messages as $i => $message) {
            $from = '552098888100'.$i;
            $value['contacts'][] = ['wa_id' => $from, 'profile' => ['name' => $name]];
            $value['messages'][] = ['id' => "wamid.{$i}", 'from' => $from, 'timestamp' => '1750000000', ...$message];
        }

        return $payload;
    }

    /**
     * The number is unique across the whole database, so each test account gets its own.
     */
    private function account(
        string $wabaId = '1111',
        string $slug = 'akop',
        string $phoneNumberId = '2222',
    ): WhatsappAccount {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(['slug' => $slug]),
        ]);

        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'waba_id' => $wabaId,
            'access_token' => 'token-do-cliente',
        ]);

        $this->number($account, $phoneNumberId, $user);

        return $account;
    }

    private function number(WhatsappAccount $account, string $phoneNumberId, ?User $user = null): WhatsappNumber
    {
        return WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $account->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $user?->id,
            'phone_number_id' => $phoneNumberId,
            'display_phone_number' => '+55 20 90000-'.substr($phoneNumberId, -4),
        ]);
    }

    /**
     * The echo of a message the salesperson sent from the phone app.
     */
    private function echoPayload(string $to = '5520988880001'): array
    {
        return [
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'smb_message_echoes',
                    'value' => [
                        'metadata' => ['phone_number_id' => '2222'],
                        'message_echoes' => [[
                            'id' => 'wamid.ECHO',
                            'to' => $to,
                            'timestamp' => '1750000000',
                            'type' => 'text',
                            'text' => ['body' => 'Claro, te mando agora'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    /**
     * One chunk of the imported history: a thread with both ends of the
     * conversation. `from` equal to the business number is what marks the
     * outbound side.
     */
    private function historyPayload(string $threadId = '5520988880001'): array
    {
        return [
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'history',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '5520900002222',
                            'phone_number_id' => '2222',
                        ],
                        'history' => [[
                            'metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 55],
                            'threads' => [[
                                'id' => $threadId,
                                'messages' => [
                                    [
                                        'id' => 'wamid.HIST.IN',
                                        'from' => '5520988880001',
                                        'timestamp' => '1750000000',
                                        'type' => 'text',
                                        'text' => ['body' => 'Bom dia, ainda tem o modelo azul?'],
                                        'history_context' => ['status' => 'DELIVERED'],
                                    ],
                                    [
                                        'id' => 'wamid.HIST.OUT',
                                        'from' => '5520900002222',
                                        'timestamp' => '1750000060',
                                        'type' => 'text',
                                        'text' => ['body' => 'Tenho sim, passo as fotos'],
                                        'history_context' => ['status' => 'READ'],
                                    ],
                                ],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    /**
     * The receipt arrives in the same `field: messages` as the received messages.
     *
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function statusPayload(string $status, array $errors = []): array
    {
        return [
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '2222'],
                        'statuses' => [array_filter([
                            'id' => 'wamid.ECHO',
                            'status' => $status,
                            'timestamp' => '1750000001',
                            'recipient_id' => '5520988880001',
                            'errors' => $errors,
                        ])],
                    ],
                ]],
            ]],
        ];
    }

    private function messagePayload(string $phoneNumberId = '2222', string $from = '5520988880001'): array
    {
        return [
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+55 20 90000-'.substr($phoneNumberId, -4),
                            'phone_number_id' => $phoneNumberId,
                        ],
                        'contacts' => [[
                            'wa_id' => $from,
                            'profile' => ['name' => 'Maria Souza'],
                        ]],
                        'messages' => [[
                            'id' => 'wamid.IN',
                            'from' => $from,
                            'timestamp' => '1750000000',
                            'type' => 'text',
                            'text' => ['body' => 'Oi, quero saber do plano'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function postWebhook(array $payload)
    {
        $body = json_encode($payload);

        return $this->call('POST', route('whatsapp.webhook.receive'), [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }
}
