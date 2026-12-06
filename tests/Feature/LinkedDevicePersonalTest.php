<?php

namespace Tests\Feature;

use App\Enums\CustomerKind;
use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\AgendaEntry;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use App\View\Components\Customers\Timeline;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "É pessoal": what the direct connection wrote from the seller's WhatsApp for a chat that
 * turns out to be family is deleted for good, and the number is excluded in
 * the sidecar — the exclusion first, so a sidecar that cannot take it leaves
 * everything as it was.
 */
class LinkedDevicePersonalTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    private User $seller;

    private WhatsappLinkedDevice $device;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = User::factory()->create(['whatsapp_number' => '5520900000001', 'whatsapp_verified_at' => now()]);
        Tenancy::useId($this->seller->organization_id);
        $this->actingAs($this->seller);
        $this->device = WhatsappLinkedDevice::create(['user_id' => $this->seller->id, 'phone' => '5520900000001', 'status' => 'connected']);
        $this->customer = Customer::create([
            'name' => 'Mãe',
            'whatsapp_number' => '5520912345678',
            'created_by' => $this->seller->id,
            'assigned_to' => $this->seller->id,
        ]);
        foreach (['oi filho', 'vem almoçar domingo?'] as $text) {
            $this->linkedRow($text);
        }
        $this->routes = fn ($method, $path) => str_ends_with($path, '/exclude') ? [200, ['excluded' => true]] : [404, ['error' => 'not_found']];
    }

    private function linkedRow(string $text): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id,
            'user_id' => $this->seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => $text,
            'occurred_at' => now(),
            'metadata' => ['source' => Interaction::SOURCE_LINKED_DEVICE, 'direction' => 'in', 'linked_device_id' => $this->device->id],
        ]);
    }

    public function test_the_timeline_offers_it_to_the_seller_whose_whatsapp_wrote_it(): void
    {
        $this->assertStringContainsString('É pessoal?', Timeline::slot($this->customer)['content']);

        $this->actingAs(User::factory()->create(['organization_id' => $this->seller->organization_id]));
        $this->assertStringNotContainsString('É pessoal?', Timeline::slot($this->customer)['content']);
    }

    /**
     * The timeline shows a page of the history; the offer is asked of the
     * database, so linked rows past that page still count.
     */
    public function test_the_offer_holds_when_its_rows_are_past_the_first_page(): void
    {
        Interaction::where('customer_id', $this->customer->id)->update(['occurred_at' => now()->subDay()]);
        foreach (range(1, Timeline::PAGE + 5) as $n) {
            Interaction::create([
                'customer_id' => $this->customer->id,
                'user_id' => $this->seller->id,
                'type' => InteractionType::Note,
                'content' => "nota {$n}",
                'occurred_at' => now(),
                'metadata' => ['source' => Interaction::SOURCE_MANUAL],
            ]);
        }

        $content = Timeline::slot($this->customer)['content'];

        $this->assertStringNotContainsString('vem almoçar domingo?', $content);
        $this->assertStringContainsString('É pessoal?', $content);
    }

    public function test_a_chat_that_was_never_a_customer_goes_entirely(): void
    {
        ConversationInsight::create(['customer_id' => $this->customer->id, 'status' => 'done', 'content' => ['summary' => 'mãe convida para almoço']]);

        $this->postJson(route('customers.personal.store', $this->customer))
            ->assertOk()
            ->assertJsonPath('redirect', route('customers.index'));

        $this->assertSame(0, Interaction::withTrashed()->count());
        $this->assertSame(0, ConversationInsight::withTrashed()->count());
        $this->assertSoftDeleted($this->customer);

        $excluded = collect($this->calls)->firstWhere('path', "/sessions/{$this->device->id}/exclude");
        $this->assertSame(['number' => '5520912345678'], json_decode($excluded['body'], true));
    }

    public function test_a_real_customer_keeps_its_record_and_loses_only_what_akop_zap_wrote(): void
    {
        $call = Interaction::create([
            'customer_id' => $this->customer->id,
            'user_id' => $this->seller->id,
            'type' => InteractionType::Call,
            'content' => 'ligou sobre o orçamento',
            'occurred_at' => now(),
            'metadata' => ['source' => Interaction::SOURCE_MANUAL],
        ]);

        $this->postJson(route('customers.personal.store', $this->customer))->assertOk();

        $this->assertSame([$call->id], Interaction::withTrashed()->pluck('id')->all());
        $this->assertNotSoftDeleted($this->customer);
    }

    /**
     * A task the scan wrote from the chat quotes it, and an ordinary delete of
     * its message leaves the task standing. Without it a personal chat's words
     * outlived the chat this way, and kept the "customer" alive too.
     */
    public function test_what_the_scan_wrote_from_the_chat_goes_with_it(): void
    {
        $source = Interaction::where('content', 'vem almoçar domingo?')->sole();
        $scanned = $this->customer->agendaEntries()->create([
            'kind' => 'task', 'title' => 'Responder sobre o almoço', 'description' => '“vem almoçar domingo?”',
            'source' => 'auto', 'interaction_id' => $source->id,
        ]);
        $dismissed = $this->customer->agendaEntries()->create([
            'kind' => 'task', 'title' => 'Confirmar o almoço', 'source' => 'auto', 'interaction_id' => $source->id,
        ]);
        $dismissed->delete();

        $this->postJson(route('customers.personal.store', $this->customer))
            ->assertOk()
            ->assertJsonPath('redirect', route('customers.index'));

        $this->assertNull(AgendaEntry::withTrashed()->find($scanned->id));
        $this->assertNull(AgendaEntry::withTrashed()->find($dismissed->id), 'a dismissed entry still holds the quote');
        $this->assertSoftDeleted($this->customer);
    }

    public function test_an_entry_the_seller_typed_stays(): void
    {
        $typed = $this->customer->agendaEntries()->create([
            'kind' => 'task', 'title' => 'Ligar pra mãe', 'source' => 'manual',
            'interaction_id' => Interaction::where('content', 'oi filho')->value('id'),
        ]);

        $this->postJson(route('customers.personal.store', $this->customer))->assertOk();

        $this->assertModelExists($typed);
        $this->assertNotSoftDeleted($this->customer);
    }

    /**
     * A rolling read carries its summary forward and reads only rows past its
     * mark, so a summary left standing would keep the chat's words for good.
     */
    public function test_a_real_customer_keeps_no_summary_of_the_personal_chat(): void
    {
        Queue::fake();

        foreach (['ligou sobre o orçamento', 'pediu a proposta', 'confirmou a reunião'] as $note) {
            Interaction::create([
                'customer_id' => $this->customer->id,
                'user_id' => $this->seller->id,
                'type' => InteractionType::Call,
                'content' => $note,
                'occurred_at' => now(),
                'metadata' => ['source' => Interaction::SOURCE_MANUAL],
            ]);
        }

        $read = ConversationInsight::create(['customer_id' => $this->customer->id, 'status' => 'done', 'content' => ['summary' => 'mãe convida para almoço', 'covered_through_id' => PHP_INT_MAX]]);

        $this->postJson(route('customers.personal.store', $this->customer))->assertOk();

        $this->assertNull(ConversationInsight::withTrashed()->find($read->id));

        // What is left is read from nothing, so it cannot inherit the summary.
        $this->assertNull(ConversationInsight::where('customer_id', $this->customer->id)->sole()->content);
        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    /**
     * A colleague thread is hidden from every customer read, so the "is it
     * still there?" check after the delete must look past that, or a thread
     * that kept its agenda is told it was removed.
     */
    public function test_a_colleague_thread_that_keeps_its_agenda_is_not_told_it_was_removed(): void
    {
        $this->customer->forceFill(['kind' => CustomerKind::Colleague])->save();
        $this->customer->agendaEntries()->create(['kind' => 'task', 'title' => 'Mandar a planilha', 'source' => 'manual']);

        $this->postJson(route('customers.personal.store', $this->customer))
            ->assertOk()
            ->assertJsonMissingPath('redirect')
            ->assertJsonPath('message', '2 mensagem(ns) pessoal(is) removida(s). Nada mais desse número vai entrar pelo seu WhatsApp.');
    }

    public function test_nothing_is_deleted_when_the_sidecar_cannot_take_the_exclusion(): void
    {
        $this->routes = fn () => [503, ['error' => 'down']];

        $this->postJson(route('customers.personal.store', $this->customer))->assertStatus(503);

        $this->assertSame(2, Interaction::count());
        $this->assertNotSoftDeleted($this->customer);
    }

    public function test_a_colleague_cannot_delete_another_sellers_rows(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $this->actingAs($colleague);

        $this->postJson(route('customers.personal.store', $this->customer));

        $this->assertSame(2, Interaction::count());
        $this->assertSame([], $this->calls);
    }
}
