<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use App\View\Components\Profile\WhatsappSetup;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The pairing triage: the seller unticks the personal chats, and the list is
 * asked of the sidecar while the screen renders and never stored.
 */
class LinkedDeviceTriageTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    private User $seller;

    private WhatsappLinkedDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.whatsapp.assistant.number' => '5520999999999']);
        $this->seller = User::factory()->create(['whatsapp_number' => '5520900000001', 'whatsapp_verified_at' => now()]);
        Tenancy::useId($this->seller->organization_id);
        $this->actingAs($this->seller);
        $this->device = WhatsappLinkedDevice::create([
            'user_id' => $this->seller->id,
            'phone' => '5520900000001',
            'status' => 'connected',
            'triage_state' => 'pending',
            'triage_expires_at' => now()->addHours(20),
        ]);

        $this->routes = fn ($method, $path, $input) => match (true) {
            $method === 'GET' && str_ends_with($path, '/triage') => [200, [
                'state' => 'pending',
                'expiresAt' => now()->addHours(20)->getTimestampMs(),
                'chats' => [
                    ['number' => '5520912345678', 'pushName' => 'Mãe', 'lastAt' => now()->getTimestampMs(), 'count' => 40],
                    ['number' => '5520987654321', 'pushName' => 'Carlos Obra', 'lastAt' => now()->getTimestampMs(), 'count' => 12],
                    ['number' => null, 'pushName' => null, 'lastAt' => 0, 'count' => 3],
                ],
            ]],
            $method === 'POST' && str_ends_with($path, '/triage') => [200, ['kept' => 1, 'excluded' => count($input['exclude'])]],
            str_contains($path, '/events') => [200, ['events' => []]],
            default => [200, ['status' => 'connected', 'triage' => ['state' => 'done']]],
        };
    }

    public function test_the_card_asks_for_the_triage_with_its_deadline(): void
    {
        $card = WhatsappSetup::slot($this->seller->fresh())['content'];

        $this->assertStringContainsString('Escolha as conversas que ficam de fora', $card);
        $this->assertStringContainsString(route('profile.linked-device.triage', $this->seller), $card);
    }

    public function test_the_screen_lists_the_chats_known_customers_first_and_no_number_never(): void
    {
        Customer::create([
            'name' => 'Carlos',
            'whatsapp_number' => '552087654321',
            'created_by' => $this->seller->id,
            'assigned_to' => $this->seller->id,
        ]);

        $content = $this->getJson(route('profile.linked-device.triage', $this->seller))->assertOk()->json('content');

        $this->assertStringContainsString('Já é cliente', $content);
        $this->assertLessThan(strpos($content, 'Mãe'), strpos($content, 'Carlos Obra'));
        $this->assertSame(2, substr_count($content, 'name="personal[]"'));
        $this->assertStringContainsString('data-ak-check-all="personal[]"', $content);
    }

    public function test_submitting_sends_the_personal_numbers_and_closes_the_triage(): void
    {
        $this->postJson(route('profile.linked-device.triage.store', $this->seller), ['personal' => ['5520912345678']])
            ->assertOk()
            ->assertJsonPath('modalIdToClose', 'main-modal');

        $submitted = collect($this->calls)->first(fn ($call) => $call['method'] === 'POST' && str_ends_with($call['path'], '/triage'));
        $this->assertSame(['exclude' => ['5520912345678']], json_decode($submitted['body'], true));
        $this->assertSame('done', $this->device->refresh()->triage_state);
    }

    public function test_only_the_seller_sees_their_triage(): void
    {
        $admin = User::factory()->admin()->create(['organization_id' => $this->seller->organization_id]);
        $this->actingAs($admin);

        $this->getJson(route('profile.linked-device.triage', $this->seller))->assertForbidden();
        $this->postJson(route('profile.linked-device.triage.store', $this->seller), ['personal' => []])->assertForbidden();
        $this->assertSame([], $this->calls);
    }

    public function test_there_is_no_triage_once_it_was_answered(): void
    {
        $this->device->update(['triage_state' => 'done']);

        $this->getJson(route('profile.linked-device.triage', $this->seller))->assertNotFound();
    }
}
