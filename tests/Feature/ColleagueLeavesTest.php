<?php

namespace Tests\Feature;

use App\Actions\LinkedDevice\RecordLinkedDeviceMessages;
use App\Actions\Organizations\ConvertColleagueThreads;
use App\Actions\Organizations\RemoveMember;
use App\Enums\CustomerKind;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Somebody who leaves the team stops being a colleague, and the conversations
 * other people had with them become conversations with a customer (README,
 * "Colleague conversations", "When the colleague leaves").
 *
 * The bug it pins: a thread is found before anything else, so after the person
 * was removed every message from their number kept landing in a private thread
 * that no pipeline reads, while they showed on the team's side as a colleague.
 */
class ColleagueLeavesTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const ANA = '5520900000001';

    private const PEDRO = '5520987650002';

    private const RITA = '5520900000003';

    private User $ana;

    private User $pedro;

    private User $rita;

    private WhatsappLinkedDevice $anasDevice;

    private WhatsappLinkedDevice $ritasDevice;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('media');

        $this->ana = User::factory()->create(['name' => 'Ana Souza', 'whatsapp_number' => self::ANA, 'whatsapp_verified_at' => now()]);
        Tenancy::useId($this->ana->organization_id);
        $this->pedro = $this->teammate(self::PEDRO, 'Pedro Lima');
        $this->rita = $this->teammate(self::RITA, 'Rita Dias');
        $this->anasDevice = WhatsappLinkedDevice::create(['user_id' => $this->ana->id, 'phone' => self::ANA, 'status' => 'connected']);
        $this->ritasDevice = WhatsappLinkedDevice::create(['user_id' => $this->rita->id, 'phone' => self::RITA, 'status' => 'connected']);
    }

    public function test_removing_the_colleague_turns_the_thread_into_the_owners_customer(): void
    {
        $this->hear($this->anasDevice, self::ANA);
        $thread = Customer::threadsOf($this->ana)->sole();
        $thread->agendaEntries()->create(['kind' => 'task', 'title' => 'Mandar a planilha', 'source' => 'manual']);

        $this->remove($this->pedro);

        $customer = Customer::sole();
        $this->assertSame($thread->id, $customer->id);
        $this->assertSame(CustomerKind::Customer, $customer->kind);
        $this->assertNull($customer->colleague_user_id);
        $this->assertSame($this->ana->id, $customer->assigned_to);
        $this->assertSame(1, $customer->interactions()->count());
        $this->assertSame(1, $customer->agendaEntries()->count());
        $this->assertSame(0, Customer::threadsOf($this->ana)->count());
    }

    /**
     * What was said stays its line owner's: moving a message rewrites its
     * customer and nothing about who may read it.
     */
    public function test_a_moved_message_keeps_the_line_owner_who_reads_it(): void
    {
        $this->hear($this->anasDevice, self::ANA);
        $message = Interaction::sole();

        $this->remove($this->pedro);

        $this->assertSame($message->user_id, Interaction::sole()->user_id);
    }

    public function test_a_customer_who_already_has_the_number_takes_the_history(): void
    {
        $existing = Customer::create([
            'name' => 'Pedro Lima', 'whatsapp_number' => self::PEDRO, 'phone' => self::PEDRO,
            'assigned_to' => $this->ana->id, 'created_by' => $this->ana->id,
        ]);
        $this->hear($this->anasDevice, self::ANA);
        $thread = Customer::threadsOf($this->ana)->sole();
        $thread->agendaEntries()->create(['kind' => 'task', 'title' => 'Mandar a planilha', 'source' => 'manual']);

        $this->remove($this->pedro);

        $this->assertSame($existing->id, Customer::sole()->id);
        $this->assertSame(1, $existing->interactions()->count());
        $this->assertSame(1, $existing->agendaEntries()->count());
        $this->assertNull(Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->withTrashed()->find($thread->id));
    }

    /** Two owners had a thread with the same person: one customer, both histories. */
    public function test_two_owners_threads_with_the_same_person_become_one_customer(): void
    {
        $this->hear($this->anasDevice, self::ANA);
        $this->hear($this->ritasDevice, self::RITA);

        $this->remove($this->pedro);

        $customer = Customer::sole();
        $this->assertSame(2, $customer->interactions()->count());
        $this->assertSame(0, Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->where('kind', CustomerKind::Colleague)->count());
    }

    /** The reason the thread had to go: the next message found it before anything else. */
    public function test_a_message_after_the_removal_lands_on_the_customer(): void
    {
        $this->hear($this->anasDevice, self::ANA);
        $this->remove($this->pedro);

        $this->assertSame(['created'], $this->hear($this->anasDevice, self::ANA, ['text' => 'oi, tudo bem?']));

        $this->assertSame(0, Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->where('kind', CustomerKind::Colleague)->count());
        $this->assertSame(2, Customer::sole()->interactions()->count());
    }

    /**
     * Under Coexistence the line outlives the person, and the resolver refuses
     * an organization's number as a customer: a customer made of it would
     * receive nothing, so the thread keeps the conversation.
     */
    public function test_a_number_that_is_still_an_organization_line_stays_a_thread(): void
    {
        $this->businessLineOf($this->pedro);
        $this->hear($this->anasDevice, self::ANA);

        $this->remove($this->pedro);

        $this->assertSame(0, Customer::count());
        $this->assertSame(1, Customer::threadsOf($this->ana)->count());
    }

    public function test_the_threads_of_people_still_on_the_team_are_left_alone(): void
    {
        $this->hear($this->anasDevice, self::ANA);
        $this->hear($this->anasDevice, self::ANA, ['number' => self::RITA]);

        $this->remove($this->pedro);

        $threads = Customer::threadsOf($this->ana)->get();
        $this->assertSame([$this->rita->id], $threads->pluck('colleague_user_id')->all());
    }

    /** The members removed before the conversion existed. */
    public function test_the_sweep_converts_for_members_who_already_left_and_only_once(): void
    {
        $this->hear($this->anasDevice, self::ANA);
        $this->hear($this->anasDevice, self::ANA, ['number' => self::RITA]);
        $this->pedro->delete();
        // Still on the team, with no handset paired: not somebody who left, and
        // nothing about her number would stop the sweep from converting her.
        $this->rita->forceFill(['whatsapp_number' => null])->save();

        $this->assertSame(1, app(ConvertColleagueThreads::class)->forEveryoneWhoLeft());

        $this->assertSame(self::PEDRO, Customer::sole()->whatsapp_number);
        $this->assertSame([$this->rita->id], Customer::threadsOf($this->ana)->pluck('colleague_user_id')->all());
        $this->assertSame(0, app(ConvertColleagueThreads::class)->forEveryoneWhoLeft());
    }

    // ---------------------------------------------------------------- helpers

    private function remove(User $member): void
    {
        app(RemoveMember::class)->handle($member->refresh());
    }

    private function teammate(string $number, string $name): User
    {
        return User::factory()->create([
            'organization_id' => $this->ana->organization_id,
            'name' => $name,
            'whatsapp_number' => $number,
            'whatsapp_verified_at' => now(),
        ]);
    }

    /**
     * A message from a teammate heard on the owner's linked device.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<int, string>
     */
    private function hear(WhatsappLinkedDevice $device, string $receivedBy, array $overrides = []): array
    {
        static $seq = 100;

        $rows = [[
            'seq' => ++$seq,
            'id' => '3EB0'.strtoupper(bin2hex(random_bytes(6))),
            'number' => self::PEDRO,
            'lid' => null,
            'fromMe' => false,
            'at' => now()->getTimestampMs(),
            'kind' => 'text',
            'text' => 'me manda a planilha do Grupo X até sexta',
            'via' => 'live',
            'pushName' => null,
            'receivedBy' => $receivedBy,
            'receivedAt' => now()->getTimestampMs(),
            ...$overrides,
        ]];

        return array_column(app(RecordLinkedDeviceMessages::class)->handle($device->refresh(), $rows), 'state');
    }

    /** Coexistence: the colleague's login handset is their business line. */
    private function businessLineOf(User $colleague): void
    {
        $account = WhatsappAccount::create(['user_id' => $colleague->id, 'waba_id' => 'WABA-'.$colleague->id, 'access_token' => 't']);
        WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $colleague->id,
            'phone_number_id' => 'LINE-'.$colleague->id,
            'display_phone_number' => '+55 20 98765-0002',
        ]);
    }
}
