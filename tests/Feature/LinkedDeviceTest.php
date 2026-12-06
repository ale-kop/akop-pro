<?php

namespace Tests\Feature;

use App\Actions\LinkedDevice\PairLinkedDevice;
use App\Actions\LinkedDevice\SyncLinkedDevice;
use App\Actions\LinkedDevice\UnlinkLinkedDevice;
use App\Exceptions\LinkedDeviceAlarm;
use App\Exceptions\LinkedDevicePairingRefused;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Support\LinkedDevice\Sidecar;
use App\Support\LinkedDevice\SidecarException;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Exceptions;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The direct connection, phase 1 step 1a: Laravel's side of the sidecar's control port.
 *
 * The fake sidecar signs its answers exactly as direct-connection/src/service/control.js
 * does, so every test here also exercises the signature check; the one that
 * answers unsigned is the proof the check is there.
 */
class LinkedDeviceTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    public function test_it_pairs_the_sellers_own_handset_and_returns_the_code(): void
    {
        $seller = $this->seller();
        $this->routes = fn ($method, $path, $input) => [200, ['code' => 'ABCD2345']];

        [$device, $code] = app(PairLinkedDevice::class)->handle($seller);

        $this->assertSame('ABCD2345', $code);
        $this->assertSame('pairing', $device->status);
        $this->assertSame("/sessions/{$device->id}/pair", $this->calls[0]['path']);
        $this->assertSame(['phone' => '5520987654321', 'history' => true], json_decode($this->calls[0]['body'], true));
    }

    public function test_it_refuses_before_asking_the_sidecar(): void
    {
        $cases = [
            'off' => fn () => config(['akop.direct.enabled' => false]),
        ];

        foreach (array_keys($cases) as $i => $case) {
            $arrange = $cases[$case];
            $seller = $this->seller(['whatsapp_number' => '552098765432'.$i]);
            $arrange();

            try {
                app(PairLinkedDevice::class)->handle($seller);
                $this->fail("paired while {$case}");
            } catch (LinkedDevicePairingRefused) {
                $this->assertSame([], $this->calls, $case);
                $this->assertSame(0, WhatsappLinkedDevice::count(), $case);
            }
        }
    }

    public function test_it_refuses_a_seller_with_no_verified_handset(): void
    {
        $seller = $this->seller(['whatsapp_verified_at' => null]);

        $this->expectException(LinkedDevicePairingRefused::class);
        app(PairLinkedDevice::class)->handle($seller);
    }

    public function test_it_refuses_a_number_coexistence_already_reads(): void
    {
        $seller = $this->seller();
        $account = WhatsappAccount::create(['user_id' => $seller->id, 'waba_id' => '1111', 'access_token' => 't']);
        // Written without the mobile ninth digit: the match is PhoneNumber's, not a string compare.
        WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'phone_number_id' => 'pn-1',
            'display_phone_number' => '+55 20 8765-4321',
        ]);

        try {
            app(PairLinkedDevice::class)->handle($seller);
            $this->fail('paired a Coexistence number');
        } catch (LinkedDevicePairingRefused $e) {
            $this->assertStringContainsString('conexão oficial da Meta', $e->getMessage());
            $this->assertSame([], $this->calls);
        }
    }

    public function test_it_refuses_a_second_live_device_for_the_same_seller(): void
    {
        $seller = $this->seller();
        $this->routes = fn () => [200, ['code' => 'ABCD2345']];
        app(PairLinkedDevice::class)->handle($seller);

        $this->expectException(LinkedDevicePairingRefused::class);
        app(PairLinkedDevice::class)->handle($seller);
    }

    public function test_a_number_live_in_another_organization_is_refused_without_saying_so(): void
    {
        // Another organization already reads this number — a row only that
        // organization can see, which the live-number index sees anyway.
        $elsewhere = User::factory()->create();
        Tenancy::runFor($elsewhere->organization_id, fn () => WhatsappLinkedDevice::create([
            'user_id' => $elsewhere->id,
            'phone' => '5520987654321',
        ]));

        $seller = $this->seller();
        $this->routes = fn () => [200, ['code' => 'ABCD2345']];

        try {
            app(PairLinkedDevice::class)->handle($seller);
            $this->fail('two live devices for one number');
        } catch (LinkedDevicePairingRefused $e) {
            $this->assertStringNotContainsString('outra', $e->getMessage());
            $this->assertSame([], $this->calls);
        }
    }

    public function test_a_sidecar_that_cannot_pair_ends_the_device(): void
    {
        $seller = $this->seller();
        $this->routes = fn () => [409, ['error' => 'fleet stopped']];

        try {
            app(PairLinkedDevice::class)->handle($seller);
            $this->fail('paired through a refusing sidecar');
        } catch (LinkedDevicePairingRefused) {
            $device = WhatsappLinkedDevice::sole();
            $this->assertTrue($device->isEnded());
            $this->assertSame('system', $device->ended_by);
        }
    }

    public function test_an_unsigned_answer_is_not_believed(): void
    {
        $this->seller();
        // Through the one closure setUp installed: a second Http::fake() would
        // never be reached (AGENTS.md, "Http::fake() accumulates").
        $this->routes = fn () => [200, ['code' => 'EVIL0000']];
        $this->signs = false;

        $this->expectException(SidecarException::class);
        app(Sidecar::class)->pair(1, '5520987654321');
    }

    public function test_sync_copies_the_trail_once_and_follows_the_status(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321']);

        $this->routes = fn ($method, $path) => str_contains($path, '/events')
            ? [200, ['events' => [
                ['seq' => 1, 'type' => 'pairing', 'data' => [], 'at' => 1793300000000],
                ['seq' => 2, 'type' => 'paired', 'data' => ['platform' => 'iphone', 'business' => false], 'at' => 1793300030000],
                ['seq' => 3, 'type' => 'connected', 'data' => [], 'at' => 1793300035000],
            ]]]
            : [200, ['status' => 'connected', 'platform' => 'iphone', 'business' => false, 'pairedAt' => 1793300030000, 'lastConnectedAt' => 1793300035000]];

        app(SyncLinkedDevice::class)->handle($device);
        app(SyncLinkedDevice::class)->handle($device->refresh());

        $this->assertSame(['pairing', 'paired', 'connected'], $device->events()->orderBy('seq')->pluck('type')->all());
        $this->assertSame(3, $device->events_read_seq);
        $this->assertSame('connected', $device->status);
        $this->assertSame('iphone', $device->platform);
        // The second read asked from where the first stopped.
        $this->assertStringEndsWith('/events?after=3', collect($this->calls)->where('method', 'GET')->pluck('path')->filter(fn ($p) => str_contains($p, 'events'))->last());
    }

    public function test_a_trail_event_that_needs_a_person_is_reported_once(): void
    {
        Exceptions::fake();
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321']);
        $this->routes = fn ($method, $path) => str_contains($path, '/events')
            ? [200, ['events' => str_ends_with($path, 'after=0')
                ? [['seq' => 1, 'type' => 'hourly', 'data' => ['missing' => 1], 'at' => 1793300000000],
                    ['seq' => 2, 'type' => 'reconciliation_mismatch', 'data' => ['missing' => 1], 'at' => 1793300000000]]
                : []]]
            : [200, ['status' => 'connected']];

        app(SyncLinkedDevice::class)->handle($device);
        app(SyncLinkedDevice::class)->handle($device->refresh());

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(LinkedDeviceAlarm::class);
    }

    public function test_an_ended_device_is_never_revived_by_the_sidecar(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321']);
        $device->end('us', 'member_removed');

        // A sidecar that has not heard yet keeps saying "connected".
        $this->routes = fn ($method, $path) => str_contains($path, '/events') ? [200, ['events' => []]] : [200, ['status' => 'connected']];
        app(SyncLinkedDevice::class)->handle($device);

        $this->assertSame('ended', $device->refresh()->status);
    }

    public function test_the_sidecar_ending_a_device_ends_it_here(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321']);
        $this->routes = fn ($method, $path) => str_contains($path, '/events')
            ? [200, ['events' => [['seq' => 1, 'type' => 'ended', 'data' => ['by' => 'phone', 'code' => 401], 'at' => 1793300000000]]]]
            : [200, ['status' => 'ended', 'endedBy' => 'phone']];

        app(SyncLinkedDevice::class)->handle($device);

        $device->refresh();
        $this->assertTrue($device->isEnded());
        $this->assertSame('phone', $device->ended_by);
        $this->assertSame(401, $device->events()->sole()->code);
    }

    public function test_unlink_records_what_confirmed_it(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321', 'status' => 'connected']);
        $this->routes = fn ($method, $path) => match (true) {
            str_ends_with($path, '/unlink') => [200, ['outcome' => 'result']],
            str_contains($path, '/events') => [200, ['events' => []]],
            default => [200, ['status' => 'connected']],
        };

        $this->assertSame('result', app(UnlinkLinkedDevice::class)->handle($device));

        $device->refresh();
        $this->assertTrue($device->isEnded());
        $this->assertSame(['us', 'result'], [$device->ended_by, $device->unlink_outcome]);
    }

    public function test_a_device_cannot_be_ended_through_update(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321']);

        // Strict outside production; in production the columns are dropped silently.
        try {
            $device->update(['ended_at' => now(), 'ended_by' => 'us']);
        } catch (MassAssignmentException) {
        }

        $this->assertFalse($device->refresh()->isEnded());
    }

    public function test_the_pair_command_prints_the_code_from_outside_any_tenant(): void
    {
        $seller = $this->seller();
        Tenancy::forget();
        $this->routes = fn ($method, $path) => match (true) {
            str_ends_with($path, '/pair') => [200, ['code' => 'WXYZ6789']],
            str_contains($path, '/events') => [200, ['events' => []]],
            default => [200, ['status' => 'connected', 'platform' => 'iphone', 'business' => false]],
        };

        $this->artisan('direct:pair', ['user' => $seller->id])
            ->expectsOutputToContain('WXYZ6789')
            ->assertSuccessful();
    }

    public function test_status_prints_what_each_device_received_and_where_it_went(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => $seller->whatsapp_number, 'status' => 'connected', 'triage_state' => 'done']);
        $this->routes = fn ($method, $path) => match (true) {
            $path === '/fleet' => [200, ['stopped' => ['stopped' => false], 'sessions' => []]],
            str_contains($path, '/events') => [200, ['events' => []]],
            default => [200, ['status' => 'connected', 'counts' => ['messages' => ['chat:text:outbox' => 3, 'chat:text:outbox:no_number' => 1], 'failures' => []]]],
        };

        Tenancy::forget();
        $this->artisan('direct:status')
            ->expectsOutputToContain("#{$device->id} mensagens: chat:text:outbox=3  chat:text:outbox:no_number=1")
            ->expectsOutputToContain("#{$device->id} falhas: —")
            ->assertSuccessful();
    }

    public function test_a_stopped_session_is_resumed_by_a_person(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => $seller->whatsapp_number, 'status' => 'degraded']);
        $this->routes = fn ($method, $path) => $method === 'POST' && $path === "/sessions/{$device->id}/resume"
            ? [200, ['status' => 'reconnecting']]
            : [404, ['error' => 'not_found']];

        Tenancy::forget();
        $this->artisan('direct:resume', ['user' => $seller->id])
            ->expectsOutputToContain('reconnecting')
            ->assertSuccessful();
    }

    public function test_an_open_breaker_reaches_flare(): void
    {
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => $seller->whatsapp_number, 'status' => 'connected']);
        $this->routes = fn ($method, $path) => str_contains($path, '/events')
            ? [200, ['events' => [['seq' => 1, 'type' => 'breaker_open', 'at' => now()->getTimestampMs(), 'data' => ['reason' => 'decrypt_failures_10min']]]]]
            : [200, ['status' => 'degraded', 'reason' => 'decrypt_failures_10min']];
        Exceptions::fake();

        app(SyncLinkedDevice::class)->handle($device);

        Exceptions::assertReported(fn (LinkedDeviceAlarm $e) => str_contains($e->getMessage(), 'breaker_open'));
    }
}
