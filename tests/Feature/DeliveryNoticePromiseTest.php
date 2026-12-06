<?php

namespace Tests\Feature;

use App\Models\AssistantMessage;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\View\Components\Profile\WhatsappSetup;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Te aviso quando uma mensagem sua não for entregue" is a promise only a line
 * with delivery receipts can keep: the notice comes from Meta's receipts
 * (`RecordWhatsAppEvent` → `NotifyFailedMessage`), and the direct connection, now how every
 * new number connects, reads without them. Every place that makes the
 * promise asks `User::receivesDeliveryNotices()` first.
 */
class DeliveryNoticePromiseTest extends TestCase
{
    use DrivesTheAssistant, RefreshesTenantDatabase;

    private const PROMISE = 'não for entregue';

    public function test_the_welcome_promises_it_only_with_a_coexistence_line(): void
    {
        $seller = $this->pairedSeller();
        $this->assertStringNotContainsString(self::PROMISE, $this->welcome($seller));

        $this->coexistenceLine($seller);
        $this->assertStringContainsString(self::PROMISE, $this->welcome($seller));
    }

    public function test_turning_notices_back_on_promises_it_only_with_a_coexistence_line(): void
    {
        $seller = $this->pairedSeller();
        $reply = $this->deliver($seller, 'avisos');
        $this->assertStringContainsString('Avisos religados', $reply);
        $this->assertStringNotContainsString(self::PROMISE, $reply);

        $this->coexistenceLine($seller);
        $this->assertStringContainsString(self::PROMISE, $this->deliver($seller, 'avisos'));
    }

    public function test_the_setup_flow_s_last_screen_promises_it_only_with_a_coexistence_line(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520999999999');

        $seller = $this->pairedSeller();
        WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520988880001', 'status' => 'connected']);
        $this->assertStringNotContainsString(self::PROMISE, $this->card($seller));

        $this->coexistenceLine($seller);
        $this->assertStringContainsString(self::PROMISE, $this->card($seller));
    }

    private function welcome(User $seller): string
    {
        Tenancy::useId($seller->organization_id);

        $inbound = AssistantMessage::create([
            'user_id' => $seller->id,
            'direction' => 'in',
            'content' => 'PAREAR 1234',
            'intent' => AssistantMessage::INTENT_PAIRING,
            'status' => 'pending',
            'wa_message_id' => 'wamid.'.uniqid(),
        ]);

        Tenancy::forget();
        $this->runJob($seller, $inbound);
        Tenancy::useId($seller->organization_id);

        return AssistantMessage::where('direction', 'out')->latest('id')->first()->content;
    }

    private function card(User $seller): string
    {
        $this->actingAs($seller = $seller->fresh());

        return WhatsappSetup::slot($seller)['content'];
    }

    private function coexistenceLine(User $seller): void
    {
        Tenancy::useId($seller->organization_id);

        WhatsappNumber::create([
            'whatsapp_account_id' => WhatsappAccount::create(['user_id' => $seller->id, 'waba_id' => 'WABA-'.$seller->id, 'access_token' => 't'])->id,
            'user_id' => $seller->id,
            'phone_number_id' => 'PN-'.$seller->id,
            'display_phone_number' => '+55 20 98888-0001',
            'last_event_at' => now(),
        ]);
    }
}
