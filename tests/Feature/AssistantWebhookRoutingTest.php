<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * One webhook URL serves every WABA, and `entry.id` is the only thing saying
 * whether an event is a customer's conversation or a salesperson writing to us.
 *
 * The failure this guards is the quiet one: without the split, a salesperson
 * texting AKOP Pro would be recorded as a **Customer whose phone is their own**,
 * and nothing about that looks wrong until somebody notices they are in their
 * own pipeline.
 */
class AssistantWebhookRoutingTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const ASSISTANT_WABA = 'AKOP-PRO-WABA';

    private const CUSTOMER_WABA = 'CLIENTE-WABA';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', self::ASSISTANT_WABA);

        // RecordWhatsAppEvent queues AI work of its own; without this the
        // customer half of these payloads would fire real calls.
        Queue::fake();
    }

    public function test_a_salespersons_message_never_becomes_a_customer(): void
    {
        $seller = $this->pairedSeller();

        (new ProcessWhatsAppWebhook($this->assistantPayload('me manda o briefing do João')))
            ->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        Tenancy::useId($seller->organization_id);

        // The whole point: their own number must not open a record.
        $this->assertNull(Customer::firstWhere('whatsapp_number', $seller->whatsapp_number));
        $this->assertSame(0, Customer::count());
        $this->assertSame(0, Interaction::count());

        $stored = AssistantMessage::inbound()->first();

        $this->assertNotNull($stored);
        $this->assertSame('me manda o briefing do João', $stored->content);
        $this->assertSame($seller->id, $stored->user_id);

        Queue::assertPushed(
            HandleAssistantCommand::class,
            fn ($job) => $job->organizationId === $seller->organization_id
                && $job->assistantMessageId === $stored->id,
        );
    }

    /**
     * The two pipelines have to coexist in one delivery: Meta batches entries
     * from several WABAs into a single POST.
     */
    public function test_a_customer_conversation_in_the_same_payload_still_processes(): void
    {
        $seller = $this->pairedSeller();
        $account = $this->customerAccount();

        $payload = ['entry' => [
            $this->assistantPayload('quem está parado?')['entry'][0],
            $this->customerPayload()['entry'][0],
        ]];

        (new ProcessWhatsAppWebhook($payload))
            ->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        Tenancy::useId($account->organization_id);
        $this->assertNotNull(Customer::firstWhere('whatsapp_number', '5520999998888'));
        $this->assertSame(1, Interaction::count());

        Tenancy::useId($seller->organization_id);
        $this->assertSame(1, AssistantMessage::inbound()->count());
    }

    /**
     * AKOP Pro's own notices produce receipts on its own WABA. Reacting to them
     * is an assistant answering itself, forever.
     */
    public function test_it_ignores_its_own_receipts_and_echoes(): void
    {
        $seller = $this->pairedSeller();

        foreach (['statuses' => ['statuses' => [['id' => 'wamid.X', 'status' => 'delivered']]],
            'smb_message_echoes' => ['message_echoes' => [['id' => 'wamid.Y', 'to' => '5520988880001']]]] as $field => $value) {
            (new ProcessWhatsAppWebhook(['entry' => [[
                'id' => self::ASSISTANT_WABA,
                'changes' => [['field' => $field === 'statuses' ? 'messages' : $field, 'value' => $value]],
            ]]]))->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));
        }

        Tenancy::useId($seller->organization_id);

        $this->assertSame(0, AssistantMessage::count());
        Queue::assertNotPushed(HandleAssistantCommand::class);
    }

    /**
     * Anyone who learns this number could otherwise make AKOP Pro emit billed
     * WhatsApp messages on demand, with our name and our quality rating on them.
     */
    public function test_an_unknown_number_gets_no_reply_at_all(): void
    {
        $this->pairedSeller();

        (new ProcessWhatsAppWebhook($this->assistantPayload('oi', from: '5599999999999')))
            ->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        Queue::assertNotPushed(HandleAssistantCommand::class);
        $this->assertNull(Tenancy::current());
    }

    /**
     * Meta redelivers anything it does not get a 200 for, and a replayed
     * command is a second paid AI call answering a question already answered.
     */
    public function test_a_redelivered_command_runs_once(): void
    {
        $seller = $this->pairedSeller();

        foreach (range(1, 2) as $ignored) {
            (new ProcessWhatsAppWebhook($this->assistantPayload('minha agenda')))
                ->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));
        }

        Tenancy::useId($seller->organization_id);

        $this->assertSame(1, AssistantMessage::inbound()->count());
        Queue::assertPushed(HandleAssistantCommand::class, 1);
    }

    /**
     * Pairing is the one thing an unrecognized number is allowed to do — that
     * is the whole design of the inbound flow.
     */
    public function test_an_unpaired_number_may_still_pair(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();

        (new ProcessWhatsAppWebhook($this->assistantPayload('PAREAR '.$code)))
            ->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        Tenancy::useId($user->organization_id);

        $this->assertSame('5520988880001', $user->fresh()->whatsapp_number);
        Queue::assertPushed(HandleAssistantCommand::class);
    }

    public function test_it_leaves_no_tenant_behind(): void
    {
        $this->pairedSeller();

        (new ProcessWhatsAppWebhook($this->assistantPayload('ajuda')))
            ->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        $this->assertNull(Tenancy::current());
    }

    /**
     * With the config unset, a blank id would equal a blank entry id and route
     * real customer conversations into the assistant.
     */
    public function test_an_unconfigured_assistant_waba_never_swallows_an_entry(): void
    {
        config()->set('services.whatsapp.assistant.waba_id', null);

        $account = $this->customerAccount();

        $payload = ['entry' => [
            // An entry with no id at all — the shape a blank config would match.
            ['id' => null, 'changes' => []],
            $this->customerPayload()['entry'][0],
        ]];

        (new ProcessWhatsAppWebhook($payload))
            ->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        Tenancy::useId($account->organization_id);

        $this->assertNotNull(Customer::firstWhere('whatsapp_number', '5520999998888'));
        $this->assertSame(0, AssistantMessage::count());
    }

    // ---------------------------------------------------------------- payloads

    private function assistantPayload(string $text, string $from = '5520988880001'): array
    {
        return ['entry' => [[
            'id' => self::ASSISTANT_WABA,
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => 'ASSISTANT-NUMBER-ID'],
                    'messages' => [[
                        'id' => 'wamid.'.md5($text.$from),
                        'from' => $from,
                        'type' => 'text',
                        'text' => ['body' => $text],
                    ]],
                ],
            ]],
        ]]];
    }

    private function customerPayload(): array
    {
        return ['entry' => [[
            'id' => self::CUSTOMER_WABA,
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => 'CUSTOMER-NUMBER-ID'],
                    'contacts' => [['wa_id' => '5520999998888', 'profile' => ['name' => 'Cliente Real']]],
                    'messages' => [[
                        'id' => 'wamid.CLIENTE',
                        'from' => '5520999998888',
                        'type' => 'text',
                        'text' => ['body' => 'Bom dia, tem desconto?'],
                    ]],
                ],
            ]],
        ]]];
    }

    // ---------------------------------------------------------------- fixtures

    private function seller(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'name' => 'Ana Souza',
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function pairedSeller(string $number = '5520988880001'): User
    {
        $user = $this->seller();

        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, $number);
        Tenancy::forget();

        return $user->fresh();
    }

    private function customerAccount(): WhatsappAccount
    {
        $owner = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        Tenancy::useId($owner->organization_id);

        $account = WhatsappAccount::create([
            'user_id' => $owner->id,
            'waba_id' => self::CUSTOMER_WABA,
            'access_token' => 'token',
        ]);

        WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $owner->id,
            'phone_number_id' => 'CUSTOMER-NUMBER-ID',
            'display_phone_number' => '+55 20 3333-3333',
        ]);

        Tenancy::forget();

        return $account;
    }
}
