<?php

namespace Tests\Feature;

use App\Mail\LinkedDeviceStalled;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevicePulse;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `direct:drain` and the third pulse: the drain beats only when the sidecar
 * answered, so one silence means either program stopped.
 */
class LinkedDevicePulseTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    public function test_a_pass_the_sidecar_answers_beats_the_pulse_and_syncs_every_organization(): void
    {
        Cache::forget('linked-device:last-tick');
        $devices = collect([User::factory()->create(), User::factory()->create()])->map(
            fn (User $user) => Tenancy::runFor($user->organization_id, fn () => WhatsappLinkedDevice::create([
                'user_id' => $user->id,
                'phone' => '55119'.random_int(10000000, 99999999),
            ])),
        );
        $this->routes = fn ($method, $path) => match (true) {
            $path === '/fleet' => [200, ['stopped' => ['stopped' => false], 'sessions' => []]],
            str_contains($path, '/events') => [200, ['events' => []]],
            default => [200, ['status' => 'connected']],
        };

        Tenancy::forget();
        $this->artisan('direct:drain', ['--once' => true])->assertSuccessful();

        $this->assertNotNull(app(LinkedDevicePulse::class)->lastBeat());
        foreach ($devices as $device) {
            $this->assertSame('connected', Tenancy::runFor($device->organization_id, fn () => $device->refresh()->status));
        }
    }

    public function test_a_sidecar_that_does_not_answer_leaves_the_pulse_alone(): void
    {
        Cache::forget('linked-device:last-tick');
        $this->routes = fn () => [503, ['error' => 'down']];

        $this->artisan('direct:drain', ['--once' => true])->assertSuccessful();

        $this->assertNull(app(LinkedDevicePulse::class)->lastBeat());
    }

    public function test_it_is_watched_only_where_the_channel_is_on(): void
    {
        config(['akop.direct.watch' => true, 'akop.direct.enabled' => false]);
        $this->assertFalse(app(LinkedDevicePulse::class)->isWatched());

        config(['akop.direct.enabled' => true]);
        $this->assertTrue(app(LinkedDevicePulse::class)->isWatched());
    }

    public function test_the_alert_is_not_queued_and_renders(): void
    {
        $mail = new LinkedDeviceStalled(lastBeatAt: now()->subMinutes(12), staleMinutes: 5, environment: 'production');

        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
        $this->assertStringContainsString('A conexão direta não deu sinal', $mail->render());
    }
}
