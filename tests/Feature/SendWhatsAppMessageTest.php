<?php

namespace Tests\Feature;

use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Enums\InteractionType;
use App\Exceptions\WhatsAppApiException;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A token's death does not always have a date marked: revocation by the
 * customer, a permission withdrawn in Meta's app and invalidation for security
 * all take the token down without touching `token_expires_at` — and a system
 * token has the column null, so a calendar check would answer "all good"
 * forever. What finds out is the first send that gets a 190.
 */
class SendWhatsAppMessageTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The send resolves its counterpart like the inbound paths, and the
        // assistant's number is never anybody's customer — so it is pinned
        // away from every number below rather than read from somebody's .env.
        config(['services.whatsapp.assistant.number' => '5520900000000']);
    }

    public function test_it_refuses_to_send_when_the_token_is_known_to_be_expired(): void
    {
        Http::fake();

        $number = $this->number(expiresAt: now()->subDay());

        $this->expectException(WhatsAppApiException::class);
        $this->expectExceptionMessage('Reconecte o WhatsApp Business');

        try {
            app(SendWhatsAppMessage::class)->from($number, '5520999999999', 'Olá');
        } finally {
            // It never even reaches Meta: we already know it will fail.
            Http::assertNothingSent();
        }
    }

    public function test_it_marks_the_token_expired_when_meta_rejects_it(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => [
                    'message' => 'Error validating access token: Session has expired.',
                    'type' => 'OAuthException',
                    'code' => 190,
                ],
            ], 401),
        ]);

        // System token: no expiry, invisible to the date-based check.
        $number = $this->number(expiresAt: null);

        $this->assertFalse($number->account->tokenExpired());

        try {
            app(SendWhatsAppMessage::class)->from($number, '5520999999999', 'Olá');
            $this->fail('Esperava WhatsAppApiException.');
        } catch (WhatsAppApiException $e) {
            $this->assertStringContainsString('Reconecte o WhatsApp Business', $e->getMessage());
        }

        // The badge in /organization, the scheduled command and the e-mail start
        // seeing what the Cloud API already knew.
        $this->assertTrue($number->account->fresh()->tokenExpired());
    }

    /**
     * An error that is not about the token must not mark the account as expired
     * — that would take down everyone's sending because of one invalid number.
     */
    public function test_it_leaves_the_token_alone_on_an_unrelated_error(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => [
                    'message' => 'Recipient phone number not in allowed list',
                    'type' => 'OAuthException',
                    'code' => 131030,
                ],
            ], 400),
        ]);

        $number = $this->number(expiresAt: null);

        try {
            app(SendWhatsAppMessage::class)->from($number, '5520999999999', 'Olá');
            $this->fail('Esperava WhatsAppApiException.');
        } catch (WhatsAppApiException $e) {
            // Meta's message arrives intact: the problem is something else.
            $this->assertStringContainsString('Recipient phone number', $e->getMessage());
        }

        $this->assertFalse($number->account->fresh()->tokenExpired());
    }

    /**
     * A sent message is not echoed back by Meta — `smb_message_echoes` only
     * mirrors the phone app. If the send itself does not write the Interaction,
     * the salesperson's half of the conversation never reaches the dossier.
     */
    public function test_it_records_the_message_it_sent_in_the_customer_timeline(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        $number = $this->number(expiresAt: null);

        app(SendWhatsAppMessage::class)->from($number, '+55 20 98888-0001', 'Bom dia!');

        // Writing to an unknown number opens the record, exactly as a message
        // arriving from one does.
        $customer = Customer::firstWhere('whatsapp_number', '5520988880001');

        $this->assertModelExists($customer);

        $interaction = Interaction::firstWhere('customer_id', $customer->id);

        $this->assertSame(InteractionType::WhatsApp, $interaction->type);
        $this->assertSame('Bom dia!', $interaction->content);
        $this->assertSame('out', $interaction->metadata['direction']);
        $this->assertSame('wamid.SENT', $interaction->metadata['wa_message_id']);
        $this->assertSame($number->user_id, $interaction->user_id);
    }

    /**
     * `user_id` decides who may read a message's text
     * (`Interaction::textVisibleTo()`), so it is the line's owner and never
     * whoever pressed the button: a colleague sending through somebody's line
     * would otherwise take the row from its owner and give it to themselves.
     */
    public function test_a_sent_message_belongs_to_the_lines_owner_not_to_whoever_sent_it(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        $number = $this->number(expiresAt: null);
        $colleague = User::factory()->admin()->create(['organization_id' => $number->organization_id]);
        $this->actingAs($colleague);

        app(SendWhatsAppMessage::class)->from($number, '5520988880001', 'Bom dia!');

        $this->assertSame($number->user_id, Interaction::firstWhere('metadata->wa_message_id', 'wamid.SENT')->user_id);
    }

    public function test_it_records_a_sent_message_on_an_existing_customer_with_a_brazilian_variant(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        $number = $this->number(expiresAt: null);

        $customer = Customer::create([
            'created_by' => $number->user_id,
            'name' => 'Maria Souza',
            'whatsapp_number' => '552081234567',
            'phone' => '552081234567',
        ]);

        app(SendWhatsAppMessage::class)->from($number, '5520981234567', 'Bom dia!');

        $this->assertSame(1, Customer::count());
        $this->assertSame($customer->id, Interaction::firstWhere('metadata->wa_message_id', 'wamid.SENT')->customer_id);
    }

    /**
     * The point of storing Meta's id: the receipt arrives minutes later through
     * the webhook and finds the line it belongs to. Without the row written at
     * send time, `recordStatuses()` has nothing to attach to and the badge in
     * the timeline never leaves "sent".
     */
    public function test_the_delivery_receipt_finds_the_message_it_sent(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        $number = $this->number(expiresAt: null);
        $organizationId = $number->account->organization_id;

        app(SendWhatsAppMessage::class)->from($number, '5520988880001', 'Bom dia!');

        app(RecordWhatsAppEvent::class)->handle([
            'entry' => [[
                'id' => 'WABA-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => 'PHONE-1'],
                        'statuses' => [[
                            'id' => 'wamid.SENT',
                            'status' => 'read',
                            'timestamp' => '1750000001',
                            'recipient_id' => '5520988880001',
                        ]],
                    ],
                ]],
            ]],
        ]);

        // The job leaves no tenant behind: reading what it wrote means entering
        // the organization again.
        Tenancy::useId($organizationId);

        $interaction = Interaction::firstWhere('metadata->wa_message_id', 'wamid.SENT');

        $this->assertSame('read', $interaction->metadata['wa_status']);
    }

    /**
     * `handle()` also serves AKOP Pro's own number — the one that will send the
     * salesperson a nudge ("time to talk to Fulano"). Those go to a *user*, not
     * to a lead, and recording them would open a "customer" whose phone is the
     * salesperson's own. Only a send through a connected number reaches a
     * customer's timeline.
     */
    public function test_a_send_on_the_platforms_own_number_records_no_customer(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.NUDGE']]])]);

        $this->number(expiresAt: null);

        app(SendWhatsAppMessage::class)->handle('5520981234567', 'Faz tempo que você não fala com o Marcos.');

        $this->assertSame(0, Interaction::count());
        $this->assertSame(0, Customer::count());
    }

    /**
     * A refused send must leave nothing behind — a message Meta never accepted
     * would otherwise sit in the timeline looking delivered.
     */
    public function test_a_refused_send_records_no_interaction(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid', 'code' => 131030]], 400)]);

        $number = $this->number(expiresAt: null);

        try {
            app(SendWhatsAppMessage::class)->from($number, '5520988880001', 'Bom dia!');
            $this->fail('Esperava WhatsAppApiException.');
        } catch (WhatsAppApiException) {
            // The exception is what the other tests in this file cover.
        }

        $this->assertSame(0, Interaction::count());
        $this->assertSame(0, Customer::count());
    }

    private function number(?\DateTimeInterface $expiresAt): WhatsappNumber
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        $this->actingAs($user);

        $account = WhatsappAccount::create([
            'user_id' => $user->id,
            'waba_id' => 'WABA-1',
            'access_token' => 'token-do-cliente',
            'token_expires_at' => $expiresAt,
        ]);

        return WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => 'PHONE-1',
            'display_phone_number' => '+55 20 99999-9999',
            'verified_name' => 'Loja',
        ]);
    }
}
