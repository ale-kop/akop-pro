<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeConversationHistory;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Quem é o cliente": the conversation read, drawn as the one section about
 * the person. Generation is queued automatically as new WhatsApp interactions
 * land (see RecordWhatsAppEvent and AnalyzeConversationHistory::queueFor,
 * covered in WhatsAppWebhookTest and ConversationInsightJobTest); the one
 * click here is "Reler do zero", a read that inherits nothing.
 */
class ConversationInsightControllerTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_the_show_endpoint_returns_the_current_slot(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        $response = $this->getJson(route('customers.conversation-insight.show', $customer))->assertOk();

        $this->assertSame('customer-conversation-insight-slot', $response->json('updatableSlots.0.id'));
    }

    public function test_it_refuses_a_customer_from_another_organization(): void
    {
        $this->signIn();
        $otherOwner = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $stranger = Customer::withoutGlobalScopes()->create([
            'organization_id' => $otherOwner->organization_id,
            'assigned_to' => $otherOwner->id,
            'created_by' => $otherOwner->id,
            'name' => 'Fora da organização',
        ]);

        $this->getJson(route('customers.conversation-insight.show', $stranger))->assertNotFound();
    }

    /**
     * The newest row is an empty `pending` one for twenty minutes after each
     * message worth reading. Shown as "the insight", it hid the summary on
     * record exactly when the customer had just written.
     */
    public function test_a_read_on_its_way_keeps_the_summary_on_screen(): void
    {
        $customer = $this->customer($this->signIn());
        $this->read($customer);
        ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'pending']);

        $panel = $this->panel($customer);

        $this->assertStringContainsString('data-status="pending"', $panel);
        $this->assertStringContainsString('Pediu a proposta revisada.', $panel);
        $this->assertStringContainsString('Atualizando com as conversas novas…', $panel);
        $this->assertStringNotContainsString('Lendo o histórico de conversas…', $panel);
    }

    /** A failed read has no content, which used to read as "not enough history" and hide the last good one. */
    public function test_a_failed_read_keeps_the_summary_and_says_it_failed(): void
    {
        $customer = $this->customer($this->signIn());
        $this->read($customer);
        ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'failed']);

        $panel = $this->panel($customer);

        $this->assertStringContainsString('Pediu a proposta revisada.', $panel);
        $this->assertStringContainsString('A última atualização falhou.', $panel);
        $this->assertStringNotContainsString('Ainda não há histórico suficiente', $panel);
    }

    public function test_with_no_summary_yet_the_panel_says_what_is_happening(): void
    {
        $customer = $this->customer($this->signIn());

        $this->assertStringContainsString('Ainda não há histórico suficiente', $this->panel($customer));

        $failed = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'failed']);
        $this->assertStringContainsString('Não foi possível analisar o histórico.', $this->panel($customer));

        $failed->delete();
        ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'pending']);
        $this->assertStringContainsString('Lendo o histórico de conversas…', $this->panel($customer));
    }

    /**
     * One section about the person, "Quem é o cliente", drawn by the read and
     * listed in the section nav — no disclosure around it, and no second
     * narrative beside it (docs-and-specs/customer-ficha-phase-2.md).
     */
    public function test_the_read_is_the_one_section_about_the_person(): void
    {
        $customer = $this->customer($this->signIn());
        $this->read($customer);

        $html = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'Quem é o cliente'));
        $this->assertMatchesRegularExpression('~id="customer-conversation-insight-slot"[^>]*>.*?Quem é o cliente~s', $html);
        $this->assertStringContainsString('data-section-link="customer-conversation-insight-slot"', $html);
        $this->assertStringContainsString('Pediu a proposta revisada.', $html);
        $this->assertStringContainsString('Como se comunica:', $html);
        $this->assertStringNotContainsString('Histórico de conversas', $html);
        $this->assertStringNotContainsString('O que o AKOP Pro leu', $html);
        $this->assertStringNotContainsString('<details', $html);
        $this->assertStringNotContainsString('customer-briefing-slot', $html);
        $this->assertStringNotContainsString('Gerar novo', $html);
    }

    public function test_reread_from_scratch_queues_a_fresh_read_and_answers_the_pending_slot(): void
    {
        Queue::fake();

        $customer = $this->customer($this->signIn());
        $this->read($customer);

        $slot = $this->postJson(route('customers.conversation-insight.store', $customer))->assertOk()->json('updatableSlots.0.content');

        $this->assertStringContainsString('data-status="pending"', $slot);
        $this->assertStringContainsString('Pediu a proposta revisada.', $slot);
        Queue::assertPushed(AnalyzeConversationHistory::class, fn ($job) => $job->fresh);
    }

    /**
     * The seller's way to fix a wrong sentence is a note, and nothing on the
     * page would say so otherwise (README.md, "One section about the customer").
     */
    public function test_a_summary_says_how_to_correct_it(): void
    {
        $customer = $this->customer($this->signIn());

        $this->assertStringNotContainsString('Algo errado no resumo?', $this->panel($customer));

        $this->read($customer);

        $this->assertStringContainsString('Algo errado no resumo? Registre a correção numa nota no histórico; a próxima leitura a aplica.', $this->panel($customer));
    }

    /** The link is offered once there is something to redo — a summary, or a first read that failed. */
    public function test_the_reread_link_is_offered_on_a_summary_or_a_failed_first_read_and_not_before(): void
    {
        $customer = $this->customer($this->signIn());

        $this->assertStringNotContainsString('Reler do zero', $this->panel($customer));

        $failed = ConversationInsight::create(['customer_id' => $customer->id, 'status' => 'failed']);
        $this->assertStringContainsString('Reler do zero', $this->panel($customer));

        $failed->delete();
        $this->read($customer);
        $this->assertStringContainsString('Reler do zero', $this->panel($customer));
    }

    public function test_reread_from_scratch_refuses_a_customer_from_another_organization(): void
    {
        $this->signIn();
        $otherOwner = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $stranger = Customer::withoutGlobalScopes()->create([
            'organization_id' => $otherOwner->organization_id,
            'assigned_to' => $otherOwner->id,
            'created_by' => $otherOwner->id,
            'name' => 'Fora da organização',
        ]);

        $this->postJson(route('customers.conversation-insight.store', $stranger))->assertNotFound();
    }

    private function panel(Customer $customer): string
    {
        return $this->getJson(route('customers.conversation-insight.show', $customer))->assertOk()->json('updatableSlots.0.content');
    }

    private function read(Customer $customer): ConversationInsight
    {
        return ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Pediu a proposta revisada.', 'topics' => ['Proposta'], 'tone' => 'direto', 'covered_until' => '2026-11-04 10:00:00'],
        ]);
    }

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);

        return $user;
    }

    private function customer(User $owner): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => 'Fulano de Tal',
        ]);
    }
}
