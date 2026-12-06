<?php

namespace Tests\Feature;

use App\Actions\Conversation\RecordConversationHighlights;
use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\CustomerKind;
use App\Enums\HighlightKind;
use App\Enums\InteractionType;
use App\Jobs\BackfillConversationHighlights;
use App\Models\AgendaEntry;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\PendingRequestService;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The one first reading of "Destaques", for the customers the scan will not
 * read again until they write: who gets one, how the migration sends them,
 * and that it writes highlights and nothing else.
 */
class HighlightBackfillTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-05 10:00:00');

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create(), 'name' => 'Ana Souza']);
        Tenancy::useId($this->seller->organization_id);
    }

    public function test_the_migration_sends_one_spaced_job_per_customer_worth_reading(): void
    {
        Queue::fake();

        $stalled = $this->customer('Marcos Silva');
        $this->deal($stalled);
        $this->inbound($stalled, 'Achei caro, vou pensar.', now()->subDays(20));

        $promised = $this->customer('Fernanda Costa');
        $this->promise($promised);
        $this->inbound($promised, 'Te mando as medidas.', now()->subDays(10));

        // Nothing the home would ask about.
        $idle = $this->customer('Sem Nada');
        $this->inbound($idle, 'Obrigado!', now()->subDays(10));

        // Quiet for longer than any highlight would stay current.
        $gone = $this->customer('Sumido Faz Tempo');
        $this->deal($gone);
        $this->inbound($gone, 'Achei caro.', now()->subDays(ConversationHighlight::CEILING_DAYS + 5));

        // Already read by the live scan.
        $read = $this->customer('Já Lido');
        $this->deal($read);
        $said = $this->inbound($read, 'Achei caro, sinceramente.', now()->subDays(3));
        ConversationHighlight::create(['customer_id' => $read->id, 'interaction_id' => $said->id, 'kind' => HighlightKind::Objection, 'text' => 'Achou caro', 'quote' => 'Achei caro']);

        // Never a colleague thread.
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);
        $thread = Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->seller->organization_id,
            'kind' => CustomerKind::Colleague,
            'assigned_to' => $this->seller->id,
            'colleague_user_id' => $colleague->id,
            'name' => $colleague->name,
        ]);
        $this->promise($thread);
        $this->inbound($thread, 'Te passo a escala amanhã.', now()->subDays(2));

        // A migration, like the deploy runs it: nobody entered.
        Tenancy::forget();
        (require database_path('migrations/2026_11_05_114843_backfill_conversation_highlights.php'))->up();

        Queue::assertPushed(BackfillConversationHighlights::class, 2);

        // The most recently active first, the next one a lane's turn later.
        $pushed = Queue::pushed(BackfillConversationHighlights::class)->values();
        $this->assertSame([$promised->id, $stalled->id], $pushed->pluck('customerId')->all());
        $this->assertEqualsWithDelta(0, now()->diffInSeconds($pushed[0]->delay), 1);
        $this->assertEqualsWithDelta(BackfillConversationHighlights::SPACING_SECONDS, now()->diffInSeconds($pushed[1]->delay), 1);
    }

    /**
     * The whole scan prompt, every other answer thrown away: the highlight is
     * written from a message older than the scan's week, dated from when it
     * was said — and the task the reading also found is not, nor does the
     * watermark move.
     */
    public function test_the_job_writes_highlights_and_nothing_else(): void
    {
        $customer = $this->customer('Marcos Silva');
        $this->deal($customer);
        $customer->update(['pending_requests_covered_until' => now()->subDays(19)]);
        $said = $this->inbound($customer, 'Preciso receber antes do dia 20, senão não adianta.', Carbon::parse('2026-10-16 10:00:00'));

        TunedAgent::fake([json_encode([
            'pending' => [['reason' => 'cliente_pediu', 'title' => 'Enviar prazo', 'description' => null, 'quote' => 'Preciso receber antes do dia 20', 'message' => 1, 'deadline' => null, 'duplicate_of' => null]],
            'promises' => [],
            'deal' => null,
            'highlights' => [['kind' => 'timing', 'text' => 'Precisa receber antes do dia 20', 'quote' => 'Preciso receber antes do dia 20', 'message' => 1, 'deadline' => 'antes do dia 20']],
            'resolved' => [],
        ])]);

        $this->runJob($customer);

        $highlight = ConversationHighlight::sole();
        $this->assertSame($said->id, $highlight->interaction_id);
        // The 20th after 16/10, not after today.
        $this->assertSame('2026-10-20', $highlight->due_on->toDateString());
        $this->assertSame(0, AgendaEntry::where('kind', AgendaEntryKind::Task)->count());
        $this->assertSame('2026-10-17', $customer->fresh()->pending_requests_covered_until->toDateString());
    }

    /**
     * Paid once: a customer that has any highlight — the live scan got there
     * first, or an earlier dispatch did — costs nothing.
     */
    public function test_the_job_pays_nothing_for_a_customer_already_read(): void
    {
        $customer = $this->customer('Já Lido');
        $said = $this->inbound($customer, 'Achei caro, sinceramente.', now()->subDays(3));
        $existing = ConversationHighlight::create(['customer_id' => $customer->id, 'interaction_id' => $said->id, 'kind' => HighlightKind::Objection, 'text' => 'Achou caro', 'quote' => 'Achei caro']);
        $existing->delete();

        TunedAgent::fake([]);

        $this->runJob($customer);

        TunedAgent::assertNeverPrompted();
    }

    private function runJob(Customer $customer): void
    {
        Tenancy::forget();

        (new BackfillConversationHighlights($this->seller->organization_id, $customer->id))
            ->handle(app(PendingRequestService::class), app(RecordConversationHighlights::class));

        Tenancy::useId($this->seller->organization_id);
    }

    private function customer(string $name): Customer
    {
        return Customer::create(['name' => $name, 'assigned_to' => $this->seller->id, 'created_by' => $this->seller->id]);
    }

    private function deal(Customer $customer): Deal
    {
        return Deal::start($customer, ['user_id' => $this->seller->id, 'title' => 'Plano anual', 'opened_at' => now()->subDays(30)]);
    }

    private function promise(Customer $customer): AgendaEntry
    {
        return AgendaEntry::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'kind' => AgendaEntryKind::Promise,
            'title' => 'Mandar as medidas',
            'due_date' => '2026-11-10',
            'done' => false,
        ]);
    }

    private function inbound(Customer $customer, string $content, Carbon $at): Interaction
    {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $this->seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $at,
            'metadata' => ['direction' => 'in', 'wa_message_id' => 'wamid.'.uniqid()],
        ]);
    }
}
