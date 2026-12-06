<?php

namespace Tests\Feature;

use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Logging a call, a meeting or a note from the customer's own screen.
 *
 * This is the half the assistant depends on rather than a mirror of it: a note
 * dictated one-handed into WhatsApp has to be fixable somewhere, and until this
 * existed the only writers of `interactions` were the WhatsApp webhook and our
 * own outbound sender.
 */
class CustomerInteractionTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_logs_an_interaction_and_returns_the_updated_timeline(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $response = $this->postJson(route('customers.interactions.store', $customer), [
            'type' => InteractionType::Call->value,
            'content' => 'Ligou pedindo o preço por unidade.',
        ])->assertOk()->assertJsonPath('message', 'Registro salvo.');

        $interaction = Interaction::where('customer_id', $customer->id)->firstOrFail();

        $this->assertSame(InteractionType::Call, $interaction->type);
        $this->assertSame($user->id, $interaction->user_id);
        $this->assertTrue($interaction->loggedByHand());

        // Neither sent nor received: the absence is what makes
        // ConversationInsightService label it `registro` rather than attribute
        // the seller's own summary to the customer.
        $this->assertFalse($interaction->inbound());
        $this->assertFalse($interaction->outbound());

        $slot = $response->json('updatableSlots.0');
        $this->assertSame('customer-timeline-slot', $slot['id']);
        $this->assertStringContainsString('Ligou pedindo o preço por unidade.', $slot['content']);
    }

    /**
     * The form is folded behind "Nova atividade", the way "Novo negócio" is,
     * and comes back folded after a save (owner, 2026-11-11). A box always on
     * screen read as a form waiting to be filled.
     */
    public function test_the_activity_form_starts_folded_behind_its_link(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $formId = "customer-{$customer->id}-interaction-form";

        $html = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<form id="'.$formId.'" class="[^"]*\bhidden\b~', $html);
        $this->assertMatchesRegularExpression('~data-ak-toggle="'.$formId.'"[^>]*>.*?Nova atividade~s', $html);

        $slot = $this->postJson(route('customers.interactions.store', $customer), [
            'type' => InteractionType::Call->value,
            'content' => 'Ligou.',
        ])->assertOk()->json('updatableSlots.0.content');

        $this->assertMatchesRegularExpression('~<form id="'.$formId.'" class="[^"]*\bhidden\b~', $slot);
    }

    /**
     * The panel's columns are not capped and centred (owner, 2026-11-11): on a
     * wide panel `mx-auto max-w-[78rem]` left a blank band on the left. The
     * rail keeps its width and the content takes the rest.
     */
    public function test_the_panel_content_is_not_capped_and_centred(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $html = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        preg_match('~<div data-panel-scroll[^>]*>\s*<div class="([^"]*)"~', $html, $columns);

        $this->assertNotEmpty($columns, 'O painel precisa da coluna dupla logo dentro do scroll.');
        $this->assertStringContainsString('grid-cols-[minmax(0,1fr)_12.5rem]', $columns[1]);
        $this->assertStringNotContainsString('max-w-', $columns[1]);
        $this->assertStringNotContainsString('mx-auto', $columns[1]);
    }

    /**
     * `Dossier` buckets interactions by context, so a call about
     * the only live negotiation belongs in that bucket rather than under
     * "contato geral".
     *
     * This is also the invariant that made `LogInteraction` an Action: the
     * assistant attached the context and this screen did not, so the same phone
     * call was filed in two different places depending on where it was entered.
     */
    public function test_it_files_the_call_under_the_only_open_deal(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $deal = $this->deal($customer, 'Renovação 2027');

        $this->postJson(route('customers.interactions.store', $customer), [
            'type' => InteractionType::Call->value,
            'content' => 'Confirmou o orçamento.',
        ])->assertOk();

        $this->assertSame(
            $deal->id,
            Interaction::where('customer_id', $customer->id)->firstOrFail()->deal_id,
        );
    }

    /**
     * With more than one it could be, guessing would file the call under the
     * wrong deal — and the general bucket already reads correctly.
     */
    public function test_it_files_nothing_under_a_deal_when_there_is_more_than_one(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $this->deal($customer, 'Renovação 2027');
        $this->deal($customer, 'Expansão filial');

        $this->postJson(route('customers.interactions.store', $customer), [
            'type' => InteractionType::Call->value,
            'content' => 'Confirmou o orçamento.',
        ])->assertOk();

        $this->assertNull(
            Interaction::where('customer_id', $customer->id)->firstOrFail()->deal_id,
        );
    }

    /**
     * A row of that type is a message that went through Meta — the timeline
     * draws a delivery receipt on it and the silence alert reads it as traffic.
     * Typed in by hand it would be a message that looks delivered and never
     * left.
     */
    public function test_a_whatsapp_interaction_cannot_be_typed_in_by_hand(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->postJson(route('customers.interactions.store', $customer), [
            'type' => InteractionType::WhatsApp->value,
            'content' => 'Mensagem que nunca saiu.',
        ])->assertStatus(422);

        $this->assertSame(0, Interaction::where('customer_id', $customer->id)->count());
    }

    public function test_it_deletes_an_interaction_a_person_logged(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');
        $interaction = $this->logged($customer, 'Reunião de descoberta');

        $response = $this->deleteJson(
            route('customers.interactions.destroy', [$customer, $interaction])
        )->assertOk();

        $this->assertSoftDeleted($interaction);

        $slot = $response->json('updatableSlots.0');
        $this->assertStringNotContainsString('Reunião de descoberta', $slot['content']);
    }

    /**
     * The invariant, enforced rather than merely not offered: a message the
     * webhook recorded is a record of what was actually said, and removing one
     * would leave the history disagreeing with the conversation it came from.
     */
    public function test_a_message_the_webhook_recorded_cannot_be_deleted(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $received = Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $user->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'Bom dia, chegou a proposta?',
            'occurred_at' => now(),
            'metadata' => ['direction' => 'in'],
        ]);

        $this->deleteJson(route('customers.interactions.destroy', [$customer, $received]))
            ->assertForbidden();

        $this->assertModelExists($received->fresh());
    }

    /**
     * And the timeline does not offer a button for one either — the two have to
     * agree, or the screen teaches people to try something that 403s.
     */
    public function test_the_timeline_offers_a_delete_button_only_on_what_a_person_logged(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $logged = $this->logged($customer, 'Liguei hoje de manhã');

        $received = Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $user->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'Bom dia, chegou a proposta?',
            'occurred_at' => now(),
            'metadata' => ['direction' => 'in'],
        ]);

        $html = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        $this->assertStringContainsString(
            route('customers.interactions.destroy', [$customer, $logged]),
            $html,
        );

        $this->assertStringNotContainsString(
            route('customers.interactions.destroy', [$customer, $received]),
            $html,
        );
    }

    public function test_an_interaction_from_another_organization_is_not_reachable(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirCustomer = $this->customer($stranger, 'De outra organização');
        $theirs = $this->logged($theirCustomer, 'Registro alheio');

        $this->signIn();

        $this->postJson(route('customers.interactions.store', $theirCustomer), [
            'type' => InteractionType::Note->value,
            'content' => 'Nada disso.',
        ])->assertNotFound();

        $this->deleteJson(route('customers.interactions.destroy', [$theirCustomer, $theirs]))
            ->assertNotFound();
    }

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);

        return $user;
    }

    private function customer(User $owner, string $name): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => $name,
        ]);
    }

    private function deal(Customer $customer, string $title): Deal
    {
        return Deal::start($customer, [
            'title' => $title,
            'opened_at' => now(),
        ]);
    }

    private function logged(Customer $customer, string $content): Interaction
    {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'type' => InteractionType::Call,
            'content' => $content,
            'occurred_at' => now(),
            'metadata' => ['source' => Interaction::SOURCE_MANUAL],
        ]);
    }
}
