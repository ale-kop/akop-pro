<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The panel that answers "o que fazer agora" spends a model call, so the two
 * things worth pinning are who may ask for one and how.
 */
class CustomerRecommendationControllerTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_answers_with_the_rendered_slot(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        // One response: the panel's button passes `refresh: false`, so the
        // dossier's conversation re-read never runs and this is the only call.
        TunedAgent::fake([
            json_encode([
                'verdict' => 'act',
                'because' => 'Ele pediu a proposta e ninguém respondeu.',
                'channel' => 'whatsapp',
                'opening' => 'Marcos, terminei a revisão — te mando agora.',
            ]),
        ]);

        $response = $this->postJson(route('customers.recommendation.store', $customer))->assertOk();

        $slot = $response->json('updatableSlots.0');

        $this->assertSame('customer-recommendation-slot', $slot['id']);
        $this->assertStringContainsString('Agir agora', $slot['content']);
        $this->assertStringContainsString('Marcos, terminei a revisão', $slot['content']);
    }

    /**
     * The last step of the advice, on the screen: the opening line, in the
     * customer's chat, ready to send.
     *
     * It is a link and never a Send button — the salesperson's own WhatsApp
     * does the sending, which is what keeps the message native and free of
     * Meta's Service Message charge from 2026-10-01. A customer with no number
     * has no chat to open and gets the line on its own.
     */
    public function test_the_panel_offers_to_open_the_chat_with_the_message(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['whatsapp_number' => '5520988880777']);

        TunedAgent::fake([
            json_encode([
                'verdict' => 'act',
                'because' => 'Ele pediu a proposta e ninguém respondeu.',
                'channel' => 'whatsapp',
                'opening' => 'Marcos, terminei a revisão — te mando agora.',
            ]),
        ]);

        $content = $this->postJson(route('customers.recommendation.store', $customer))
            ->assertOk()
            ->json('updatableSlots.0.content');

        $this->assertStringContainsString(
            e('https://wa.me/5520988880777?text='.rawurlencode('Marcos, terminei a revisão — te mando agora.')),
            $content,
        );
    }

    public function test_the_panel_shows_no_chat_link_without_a_number(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        TunedAgent::fake([
            json_encode([
                'verdict' => 'act',
                'because' => 'Ele pediu a proposta e ninguém respondeu.',
                'channel' => 'whatsapp',
                'opening' => 'Marcos, terminei a revisão — te mando agora.',
            ]),
        ]);

        $content = $this->postJson(route('customers.recommendation.store', $customer))
            ->assertOk()
            ->json('updatableSlots.0.content');

        $this->assertStringContainsString('Marcos, terminei a revisão', $content);
        $this->assertStringNotContainsString('wa.me', $content);
    }

    /**
     * A read that costs money is still a POST.
     *
     * A GET here would be one any other page can fire from the browser of
     * whoever is signed in — an `<img src>`, as often as it likes — and each
     * one is a model call on this organization's tab.
     */
    public function test_it_cannot_be_spent_through_a_get(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        TunedAgent::fake([]);

        $this->get(route('customers.recommendation.store', $customer))->assertMethodNotAllowed();

        TunedAgent::assertNeverPrompted();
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

        TunedAgent::fake([]);

        $this->postJson(route('customers.recommendation.store', $stranger))->assertNotFound();

        TunedAgent::assertNeverPrompted();
    }

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(User $owner, array $attributes = []): Customer
    {
        $customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => 'Marcos Aurélio Pinto',
            ...$attributes,
        ]);

        Interaction::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Consegue me mandar a proposta revisada?',
            'occurred_at' => now()->subDays(2),
            'metadata' => ['direction' => 'in'],
        ]);

        return $customer;
    }
}
