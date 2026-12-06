<?php

namespace Tests\Feature;

use App\Actions\Assistant\NotifySeller;
use App\Actions\Assistant\PairSellerNumber;
use App\Actions\LinkedDevice\LinkedDeviceCanary;
use App\Actions\WhatsApp\SendWhatsAppTemplate;
use App\Enums\AgendaEntryKind;
use App\Enums\AssistantNotice;
use App\Enums\NoticeSendOutcome;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\NoticeSend;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Every attempt at a proactive notice leaves a row saying how it ended, and no
 * ending may reach the caller. `NotifySeller` runs inside a loop over every
 * salesperson, so anything it lets out costs everybody after the person it hit
 * (docs-and-specs/proactive-notices.md).
 */
class NoticeSendTest extends TestCase
{
    use RefreshesTenantDatabase;

    /** Reassigned per test: `Http::fake()` accumulates and the first stub wins. */
    private Closure $graph;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.phone_number_id', 'ASSISTANT-NUMBER-ID');
        config()->set('services.whatsapp.assistant.token', 'assistant-token');
        config()->set('services.whatsapp.assistant.number', '5520999999999');

        $this->graph = fn () => Http::response(['messages' => [['id' => 'wamid.SENT']]]);

        Http::preventStrayRequests();
        Http::fake(fn ($request) => ($this->graph)($request));
    }

    public function test_an_accepted_notice_is_recorded_with_who_it_went_to_and_what_it_is_about(): void
    {
        $seller = $this->pairedSeller();
        $customer = Customer::create(['name' => 'Marcos Silva', 'assigned_to' => $seller->id]);
        Tenancy::forget();

        $send = app(NotifySeller::class)->handle($seller, AssistantNotice::FailedMessage, ['Ana', 'Marcos', 'motivo'], $customer->id);

        // Called with no tenant, the row still lands, and none is left behind.
        $this->assertNull(Tenancy::current());
        $this->assertNotNull($send);

        Tenancy::useId($seller->organization_id);
        $row = NoticeSend::sole();
        $this->assertSame($seller->organization_id, $row->organization_id);
        $this->assertSame($seller->id, $row->user_id);
        $this->assertSame(AssistantNotice::FailedMessage, $row->notice);
        $this->assertSame($customer->id, $row->customer_id);
        $this->assertSame(NoticeSendOutcome::Accepted, $row->outcome);
        $this->assertSame('wamid.SENT', $row->wa_message_id);
    }

    /** The button opens this send, which is what makes the open countable. */
    public function test_the_notice_carries_its_own_send_on_the_button(): void
    {
        $seller = $this->pairedSeller();

        // The digest names its template per count, and the name given is the one sent.
        $send = app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ['Ana', 'x'], template: 'agenda_do_dia_1_link');

        Http::assertSent(fn ($request) => $request['template']['name'] === 'agenda_do_dia_1_link'
            && $request['template']['components'][1]['sub_type'] === 'url'
            && $request['template']['components'][1]['parameters'][0]['text'] === (string) $send->id);
    }

    public function test_a_refusal_is_recorded_and_lets_the_next_attempt_through(): void
    {
        $seller = $this->pairedSeller();
        $this->graph = fn () => Http::response(['error' => ['code' => 132001, 'message' => 'Template does not exist']], 404);

        $send = app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '1 item', 'x']);

        $this->assertNull($send);
        $this->assertSame(NoticeSendOutcome::Refused, NoticeSend::sole()->outcome);
        $this->assertFalse(Cache::has(AssistantNotice::TodayAgenda->throttleKey($seller->id)));
    }

    /**
     * The live defect: a timeout is not a `WhatsAppApiException`. It kept the
     * throttle for twenty hours and left through the digest's loop.
     */
    public function test_a_timeout_on_one_person_does_not_cost_the_people_after_them(): void
    {
        Exceptions::fake();

        $first = $this->pairedSeller('5520988880001', 'Ana Souza');
        $second = $this->pairedSeller('5520988880002', 'Bia Lima');
        $this->entryFor($first);
        $this->entryFor($second);

        $this->graph = fn ($request) => $request['to'] === '5520988880001'
            ? Http::failedConnection()
            : Http::response(['messages' => [['id' => 'wamid.SECOND']]]);

        Tenancy::forget();
        $this->artisan('assistant:daily-digest')->assertSuccessful();

        Tenancy::useId($first->organization_id);
        $this->assertSame(NoticeSendOutcome::Unknown, NoticeSend::sole()->outcome);
        $this->assertFalse(Cache::has(AssistantNotice::TodayAgenda->throttleKey($first->id)));
        Exceptions::assertReported(ConnectionException::class);

        Tenancy::useId($second->organization_id);
        $this->assertSame(NoticeSendOutcome::Accepted, NoticeSend::sole()->outcome);
        $this->assertSame('wamid.SECOND', NoticeSend::sole()->wa_message_id);
    }

    /** Whatever else is thrown is the same answer: recorded, reported, and contained. */
    public function test_anything_else_thrown_is_contained_too(): void
    {
        Exceptions::fake();

        $seller = $this->pairedSeller();

        $send = app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ["uma\nquebra", '1 item', 'x']);

        $this->assertNull($send);
        $this->assertSame(NoticeSendOutcome::Unknown, NoticeSend::sole()->outcome);
        Exceptions::assertReported(InvalidArgumentException::class);
        Http::assertNothingSent();
    }

    /** Meta has the message: a failure after it must not call it unknown, or send it twice. */
    public function test_a_failing_canary_does_not_unsend_an_accepted_notice(): void
    {
        $seller = $this->pairedSeller();

        $this->mock(LinkedDeviceCanary::class, fn ($mock) => $mock->shouldReceive('arm')->andThrow(new RuntimeException('canary down')));

        $send = app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '1 item', 'x']);

        $this->assertNotNull($send);
        $this->assertSame(NoticeSendOutcome::Accepted, NoticeSend::sole()->outcome);
        $this->assertTrue(Cache::has(AssistantNotice::TodayAgenda->throttleKey($seller->id)));
    }

    public function test_a_notice_that_was_never_attempted_leaves_no_row(): void
    {
        $seller = $this->pairedSeller();
        $notify = app(NotifySeller::class);

        $notify->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '1 item', 'x']);
        $this->assertNull($notify->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '1 item', 'x']), 'throttled');

        $seller->update(['whatsapp_notices' => false]);
        $this->assertNull($notify->handle($seller->fresh(), AssistantNotice::FailedMessage, ['Ana', 'Marcos', 'x']), 'opted out');

        $this->assertSame(1, NoticeSend::count());
    }

    public function test_a_template_with_a_link_sends_the_button_and_only_digits(): void
    {
        $sender = app(SendWhatsAppTemplate::class);

        $sender->handle('5520988880001', 'agenda_do_dia_link', ['Ana'], urlSuffix: '42');

        Http::assertSent(fn ($request) => $request['template']['components'][1] === [
            'type' => 'button',
            'sub_type' => 'url',
            'index' => '0',
            'parameters' => [['type' => 'text', 'text' => '42']],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $sender->handle('5520988880001', 'agenda_do_dia_link', ['Ana'], urlSuffix: '42?x=1');
    }

    private function pairedSeller(string $number = '5520988880001', string $name = 'Ana Souza'): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create(), 'name' => $name]);
        Tenancy::useId($user->organization_id);

        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, $number);
        Tenancy::useId($user->organization_id);

        return $user->fresh();
    }

    private function entryFor(User $seller): AgendaEntry
    {
        Tenancy::useId($seller->organization_id);
        $customer = Customer::create(['name' => 'Cliente de '.$seller->name, 'assigned_to' => $seller->id]);

        return AgendaEntry::create([
            'customer_id' => $customer->id,
            'kind' => AgendaEntryKind::Task,
            'title' => 'Enviar a proposta',
            'due_date' => today()->toDateString(),
            'done' => false,
        ]);
    }
}
