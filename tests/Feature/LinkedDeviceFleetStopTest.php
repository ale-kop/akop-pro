<?php

namespace Tests\Feature;

use App\Mail\LinkedDeviceFleetStopped;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\FleetState;
use App\Support\Tenancy;
use App\View\Components\Profile\WhatsappSetup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A fleet stop, as Laravel learns of it. The direct connection is the one way a new
 * number connects, so the sidecar stopping every session is nobody new
 * getting in: the drain records it, the setup flow says "pausada", a seller
 * whose device it holds is not offered the disconnect that would end it, and
 * staff hear of it once.
 */
class LinkedDeviceFleetStopTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.number', '5520999999999');
        config()->set('akop.ops_email', 'ops@akop.test');
        Cache::forget('linked-device:fleet-state');
        Cache::forget('linked-device:fleet-stop-alerted');
        Mail::fake();
    }

    private function fleet(bool $stopped, ?string $reason = null): array
    {
        return ['stopped' => ['stopped' => $stopped, 'reason' => $reason], 'sessions' => []];
    }

    public function test_the_drain_records_a_stop_and_mails_it_once(): void
    {
        $this->routes = fn ($method, $path) => $path === '/fleet' ? [200, $this->fleet(true, 'forbidden')] : [200, []];

        $this->artisan('direct:drain', ['--once' => true])->assertSuccessful();
        $this->artisan('direct:drain', ['--once' => true])->assertSuccessful();

        $this->assertTrue(app(FleetState::class)->stopped());
        $this->assertFalse(app(FleetState::class)->acceptsPairing());
        Mail::assertSent(LinkedDeviceFleetStopped::class, 1);
        Mail::assertSent(LinkedDeviceFleetStopped::class, fn ($mail) => $mail->reason === 'forbidden' && $mail->hasTo('ops@akop.test'));
    }

    public function test_a_resume_rearms_the_alert_for_the_next_stop(): void
    {
        $state = app(FleetState::class);

        $state->record($this->fleet(true, 'forbidden'));
        $state->record($this->fleet(false));
        $this->assertTrue($state->acceptsPairing());

        $state->record($this->fleet(true, 'forbidden'));
        Mail::assertSent(LinkedDeviceFleetStopped::class, 2);
    }

    public function test_a_running_fleet_mails_nothing_and_a_cold_cache_reads_as_running(): void
    {
        $this->assertTrue(app(FleetState::class)->acceptsPairing());

        app(FleetState::class)->record($this->fleet(false));

        Mail::assertNothingSent();
        $this->assertTrue(app(FleetState::class)->acceptsPairing());
    }

    /** The queue may be what is down, like every stall alert. */
    public function test_the_alert_is_not_queued_and_says_how_to_clear_it(): void
    {
        $mail = new LinkedDeviceFleetStopped('forbidden', 'production');

        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
        $this->assertStringContainsString('direct:resume-fleet', $mail->render());
        $this->assertStringContainsString('ninguém consegue conectar um WhatsApp novo', $mail->render());
    }

    public function test_pairing_is_refused_while_the_fleet_is_stopped(): void
    {
        app(FleetState::class)->record($this->fleet(true, 'forbidden'));
        $seller = $this->seller();

        $this->actingAs($seller)
            ->postJson(route('profile.linked-device.store', $seller))
            ->assertStatus(422)
            ->assertJsonPath('message', 'A conexão do WhatsApp está pausada no momento. Tente de novo mais tarde.');

        $this->assertSame([], $this->calls);
        $this->assertSame(0, WhatsappLinkedDevice::count());
    }

    public function test_resuming_the_fleet_clears_the_stop_here_too(): void
    {
        app(FleetState::class)->record($this->fleet(true, 'forbidden'));
        $this->routes = fn ($method, $path) => $path === '/fleet/resume' ? [200, $this->fleet(false)] : [404, []];

        $this->artisan('direct:resume-fleet')->assertSuccessful();

        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertTrue(app(FleetState::class)->acceptsPairing());
    }

    /**
     * The sync keeps why a device stopped, and forgets it once the device reads
     * again: the sidecar keeps a session's last reason after it resumes.
     */
    public function test_the_sync_keeps_the_stop_reason_only_while_stopped(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321', 'status' => 'connected']);
        $status = ['status' => 'degraded', 'reason' => 'fleet_stop'];
        $this->routes = function ($method, $path) use (&$status) {
            return match (true) {
                $path === '/fleet' => [200, $this->fleet(false)],
                str_contains($path, '/events') => [200, ['events' => []]],
                str_contains($path, '/outbox') => [200, ['rows' => []]],
                default => [200, $status],
            };
        };

        Tenancy::forget();
        $this->artisan('direct:drain', ['--once' => true])->assertSuccessful();
        $this->assertSame('fleet_stop', Tenancy::runFor($seller->organization_id, fn () => $device->refresh()->stop_reason));

        $status = ['status' => 'connected', 'reason' => 'fleet_stop'];
        $this->artisan('direct:drain', ['--once' => true])->assertSuccessful();
        $this->assertNull(Tenancy::runFor($seller->organization_id, fn () => $device->refresh()->stop_reason));
    }

    /**
     * A device the fleet stop holds comes back with the resume, so the flow
     * says to wait and offers no disconnect — disconnecting would end it. A
     * device that stopped on its own is the one the seller may reconnect.
     */
    public function test_a_device_held_by_the_fleet_stop_is_not_offered_the_disconnect(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321', 'status' => 'degraded']);
        $device->forceFill(['stop_reason' => WhatsappLinkedDevice::FLEET_STOP])->save();

        $card = $this->card($seller);
        $this->assertStringContainsString('A leitura do seu WhatsApp está pausada', $card);
        $this->assertStringNotContainsString(route('profile.linked-device.destroy', $seller), $card);

        $device->forceFill(['stop_reason' => 'breaker_open'])->save();

        $card = $this->card($seller);
        $this->assertStringContainsString('O AKOP Pro parou de ler o seu WhatsApp', $card);
        $this->assertStringContainsString(route('profile.linked-device.destroy', $seller), $card);
        $this->assertStringNotContainsString('O suporte já foi avisado', $card);
    }

    private function card(User $user): string
    {
        $this->actingAs($user = $user->fresh());

        return WhatsappSetup::slot($user)['content'];
    }
}
