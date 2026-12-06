<?php

namespace Tests\Feature;

use App\Actions\Assistant\NotifySeller;
use App\Actions\LinkedDevice\LinkedDeviceCanary;
use App\Actions\LinkedDevice\RecordLinkedDeviceMessages;
use App\Enums\AssistantNotice;
use App\Exceptions\LinkedDeviceAlarm;
use App\Models\Customer;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The canary that costs nothing: a notice the assistant sends a seller anyway
 * must reach that seller's direct-connection device within fifteen minutes.
 */
class LinkedDeviceCanaryTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const SELLER = '5520900000001';

    private const ASSISTANT = '5520999999999';

    private User $seller;

    private WhatsappLinkedDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.assistant.number' => self::ASSISTANT,
            'services.whatsapp.assistant.phone_number_id' => 'ASSISTANT-NUMBER-ID',
            'services.whatsapp.assistant.token' => 'assistant-token',
        ]);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['messages' => [['id' => 'wamid.SENT']]]));

        $this->seller = User::factory()->create(['whatsapp_number' => self::SELLER, 'whatsapp_verified_at' => now(), 'whatsapp_notices' => true]);
        Tenancy::useId($this->seller->organization_id);
        $this->device = WhatsappLinkedDevice::create(['user_id' => $this->seller->id, 'phone' => self::SELLER, 'status' => 'connected']);
    }

    public function test_a_notice_to_the_seller_arms_it(): void
    {
        Tenancy::forget();
        $this->assertNotNull(app(NotifySeller::class)->handle($this->seller, AssistantNotice::TodayAgenda, ['Ana', '1 item', 'Ligar']));
        Tenancy::useId($this->seller->organization_id);

        $this->assertNotNull($this->device->refresh()->canary_sent_at);
    }

    public function test_the_assistant_heard_on_the_device_answers_it_and_is_never_a_customer(): void
    {
        $states = app(RecordLinkedDeviceMessages::class)->handle($this->device, [[
            'seq' => 1, 'id' => 'WAMID1', 'number' => self::ASSISTANT, 'lid' => null, 'fromMe' => false,
            'at' => now()->getTimestampMs(), 'kind' => 'text', 'text' => 'Bom dia, Ana: 1 item hoje',
            'via' => 'live', 'pushName' => 'AKOP Pro', 'receivedBy' => self::SELLER, 'receivedAt' => now()->getTimestampMs(),
        ]]);

        $this->assertSame('canary', $states[0]['state']);
        $this->assertNotNull($this->device->refresh()->canary_seen_at);
        $this->assertSame(0, Customer::count());
    }

    /**
     * The morning notice is an approved template, and reaches the device as
     * one: until 2026-11-14 the sidecar dropped it as an unknown kind, so the
     * canary was answered only on days the assistant also wrote free text.
     */
    public function test_the_notice_heard_as_a_template_answers_it(): void
    {
        $states = app(RecordLinkedDeviceMessages::class)->handle($this->device, [[
            'seq' => 3, 'id' => 'WAMID3', 'number' => self::ASSISTANT, 'lid' => null, 'fromMe' => false,
            'at' => now()->getTimestampMs(), 'kind' => 'template', 'text' => '',
            'via' => 'live', 'pushName' => 'AKOP Pro', 'receivedBy' => self::SELLER, 'receivedAt' => now()->getTimestampMs(),
        ]]);

        $this->assertSame('canary', $states[0]['state']);
        $this->assertNotNull($this->device->refresh()->canary_seen_at);
    }

    public function test_another_business_template_is_nobodys_conversation(): void
    {
        $states = app(RecordLinkedDeviceMessages::class)->handle($this->device, [[
            'seq' => 4, 'id' => 'WAMID4', 'number' => '5520955554444', 'lid' => null, 'fromMe' => false,
            'at' => now()->getTimestampMs(), 'kind' => 'template', 'text' => '',
            'via' => 'live', 'pushName' => 'Loja', 'receivedBy' => self::SELLER, 'receivedAt' => now()->getTimestampMs(),
        ]]);

        $this->assertSame('skipped:template', $states[0]['state']);
        $this->assertSame(0, Customer::count());
        $this->assertNull($this->device->refresh()->canary_seen_at);
    }

    public function test_an_old_notice_replayed_by_the_history_answers_nothing(): void
    {
        $states = app(RecordLinkedDeviceMessages::class)->handle($this->device, [[
            'seq' => 2, 'id' => 'WAMID2', 'number' => self::ASSISTANT, 'lid' => null, 'fromMe' => false,
            'at' => now()->subDays(3)->getTimestampMs(), 'kind' => 'text', 'text' => 'Bom dia, Ana: 2 itens hoje',
            'via' => 'history', 'pushName' => 'AKOP Pro', 'receivedBy' => self::SELLER, 'receivedAt' => now()->getTimestampMs(),
        ]]);

        $this->assertSame('canary', $states[0]['state']);
        $this->assertNull($this->device->refresh()->canary_seen_at);
        $this->assertSame(0, Customer::count());
    }

    public function test_a_notice_unheard_for_fifteen_minutes_is_reported_once(): void
    {
        Exceptions::fake();
        $this->device->update(['canary_sent_at' => now()->subMinutes(16)]);

        app(LinkedDeviceCanary::class)->check($this->device->refresh());
        app(LinkedDeviceCanary::class)->check($this->device->refresh());

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (LinkedDeviceAlarm $e) => str_contains($e->getMessage(), 'canary_missed'));
        $this->assertNull($this->device->refresh()->canary_sent_at);
    }

    public function test_a_notice_heard_in_time_or_still_within_the_window_is_quiet(): void
    {
        Exceptions::fake();
        $this->device->update(['canary_sent_at' => now()->subMinutes(20), 'canary_seen_at' => now()->subMinutes(18)]);
        app(LinkedDeviceCanary::class)->check($this->device->refresh());

        $this->device->update(['canary_sent_at' => now()->subMinutes(5), 'canary_seen_at' => null]);
        app(LinkedDeviceCanary::class)->check($this->device->refresh());

        Exceptions::assertNothingReported();
        $this->assertNotNull($this->device->refresh()->canary_sent_at);
    }
}
