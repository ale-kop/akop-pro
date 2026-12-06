<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\LinkedDevice\UnlinkLinkedDevice;
use App\Actions\Organizations\RemoveMember;
use App\Enums\UserRole;
use App\Jobs\UnlinkLinkedDeviceFromPhone;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What takes a handset away from somebody also ends the direct-connection device
 * reading it, inside that person's own organization, and queues the unlink.
 *
 * `PairSellerNumber::bind()` is driven itself: it releases a number from other
 * accounts with a query-builder update that fires no model events, across
 * organizations, so a test that only saved a model would pass with that path
 * unhandled (direct-connection/README.md, "Session lifecycle").
 */
class LinkedDeviceEndsTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    private function sellerWithDevice(string $number = '5520987654321', array $attributes = []): array
    {
        $user = User::factory()->create(['whatsapp_number' => $number, 'whatsapp_verified_at' => now(), ...$attributes]);
        $device = Tenancy::runFor($user->organization_id, fn () => WhatsappLinkedDevice::create([
            'user_id' => $user->id,
            'phone' => $number,
            'status' => 'connected',
        ]));

        return [$user, $device];
    }

    private function deviceAsItsOwnerSeesIt(WhatsappLinkedDevice $device): WhatsappLinkedDevice
    {
        return Tenancy::runFor($device->organization_id, fn () => WhatsappLinkedDevice::findOrFail($device->id));
    }

    public function test_removing_a_member_ends_their_device_and_queues_the_unlink(): void
    {
        Queue::fake();
        [$seller, $device] = $this->sellerWithDevice();
        User::factory()->create(['organization_id' => $seller->organization_id, 'role' => UserRole::Admin]);

        Tenancy::runFor($seller->organization_id, fn () => app(RemoveMember::class)->handle($seller));

        $device = $this->deviceAsItsOwnerSeesIt($device);
        $this->assertTrue($device->isEnded());
        $this->assertSame(['us', 'member_removed'], [$device->ended_by, $device->end_reason]);
        Queue::assertPushed(UnlinkLinkedDeviceFromPhone::class, fn ($job) => $job->deviceId === $device->id
            && $job->organizationId === $device->organization_id);
    }

    public function test_a_handset_bound_in_another_organization_ends_the_old_accounts_device_in_its_own_tenant(): void
    {
        Queue::fake();
        [, $device] = $this->sellerWithDevice();
        $newcomer = User::factory()->create();

        // Bound from the newcomer's tenant, where the old device is invisible.
        Tenancy::runFor($newcomer->organization_id, fn () => app(PairSellerNumber::class)->bind($newcomer, '5520987654321'));

        $device = $this->deviceAsItsOwnerSeesIt($device);
        $this->assertTrue($device->isEnded());
        $this->assertSame('handset_reassigned', $device->end_reason);
        Queue::assertPushed(UnlinkLinkedDeviceFromPhone::class);
    }

    public function test_binding_a_different_number_ends_the_device_reading_the_old_one(): void
    {
        Queue::fake();
        [$seller, $device] = $this->sellerWithDevice();

        Tenancy::runFor($seller->organization_id, fn () => app(PairSellerNumber::class)->bind($seller, '5520912345678'));

        $this->assertSame('handset_changed', $this->deviceAsItsOwnerSeesIt($device)->end_reason);
    }

    public function test_binding_the_same_handset_under_another_spelling_ends_nothing(): void
    {
        Queue::fake();
        [$seller, $device] = $this->sellerWithDevice();

        // The mobile ninth digit dropped: the same line.
        Tenancy::runFor($seller->organization_id, fn () => app(PairSellerNumber::class)->bind($seller, '552087654321'));

        $this->assertFalse($this->deviceAsItsOwnerSeesIt($device)->isEnded());
        Queue::assertNothingPushed();
    }

    public function test_unpairing_the_handset_ends_the_device(): void
    {
        Queue::fake();
        [$seller, $device] = $this->sellerWithDevice(attributes: ['password' => 'secret-password']);

        $this->actingAs($seller);
        Tenancy::runFor($seller->organization_id, fn () => app(PairSellerNumber::class)->forget($seller));

        $this->assertSame('handset_unpaired', $this->deviceAsItsOwnerSeesIt($device)->end_reason);
    }

    public function test_the_unlink_job_enters_its_tenant_and_records_what_confirmed_it(): void
    {
        [, $device] = $this->sellerWithDevice();
        Tenancy::runFor($device->organization_id, fn () => $device->end('us', 'member_removed'));
        $this->routes = fn ($method, $path) => match (true) {
            str_ends_with($path, '/unlink') => [200, ['outcome' => 'result']],
            str_contains($path, '/events') => [200, ['events' => []]],
            default => [200, ['status' => 'ended', 'endedBy' => 'us']],
        };

        // A worker has no tenant: the job must enter one itself.
        Tenancy::forget();
        (new UnlinkLinkedDeviceFromPhone($device->organization_id, $device->id))->handle(app(UnlinkLinkedDevice::class));

        $device = $this->deviceAsItsOwnerSeesIt($device);
        $this->assertSame('result', $device->unlink_outcome);
        // Ended by its cause, not re-ended by the unlink.
        $this->assertSame('member_removed', $device->end_reason);
    }

    public function test_an_unlink_that_gave_up_says_so_in_the_trail(): void
    {
        [, $device] = $this->sellerWithDevice();

        Tenancy::forget();
        (new UnlinkLinkedDeviceFromPhone($device->organization_id, $device->id))->failed(new RuntimeException('sidecar down'));

        $this->assertSame(['unlink_failed'], Tenancy::runFor($device->organization_id, fn () => $device->events()->pluck('type')->all()));
    }
}
