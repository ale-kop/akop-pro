<?php

namespace Tests\Feature;

use App\Enums\InteractionType;
use App\Enums\MessageStatus;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The real timeline is the first screen to read `Interaction` from the database
 * — and the reason the delivery receipts exist: without the badge, a message
 * refused by Meta sits in the timeline looking exactly like a delivered one.
 */
class CustomerTimelineTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_shows_the_delivery_receipt_of_a_sent_message(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->message($customer, 'Recebeu o orçamento?', MessageStatus::Read);

        $this->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertSee('Recebeu o orçamento?')
            ->assertSee('Lida');
    }

    /**
     * The case that motivated all of it: refused by Meta must not look delivered.
     */
    public function test_it_shows_why_a_message_failed(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->message($customer, 'Oi!', MessageStatus::Failed, 'Janela de 24 horas fechada');

        $this->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertSee('Falhou')
            ->assertSee('Janela de 24 horas fechada');
    }

    /**
     * `user_id` says whose conversation this is, not who wrote the message:
     * `RecordWhatsAppEvent` stamps the salesperson who owns the number on both
     * directions. The timeline read it as authorship, so every message a
     * customer sent was signed with the salesperson's name.
     *
     * It surfaced on a transcribed voice note, where the customer speaks in the
     * first person and the seller's name sits underneath — but it was never
     * about audio: it was every inbound message on the screen.
     */
    public function test_a_received_message_is_signed_by_the_customer_not_the_salesperson(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Vale Cortinas e Tapetes');

        // Stamped on a colleague rather than on the signed-in user: the layout
        // prints the current user's own name in the header, so asserting it is
        // absent from the page would fail for a reason that has nothing to do
        // with the timeline.
        $colleague = User::factory()->create([
            'organization_id' => $user->organization_id,
            'name' => 'Analista Meta',
        ]);

        $this->incoming($customer, $colleague, 'Vocês entregam no sábado?');

        $response = $this->get(route('customers.show', $customer))->customerPanel()->assertOk();

        $response->assertSee('Vale Cortinas e Tapetes');
        $response->assertDontSee('Analista Meta');
    }

    /**
     * The other side of the same rule, and the reason it is not simply "never
     * show the user": a message the salesperson sent really is theirs, and a
     * note or a meeting has no direction at all.
     */
    public function test_a_sent_message_is_still_signed_by_the_salesperson(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $colleague = User::factory()->create([
            'organization_id' => $user->organization_id,
            'name' => 'Analista Meta',
        ]);

        $this->outgoing($customer, $colleague, 'Segue o orçamento');

        // Seen by the colleague, whose line it went out on: anybody else is not
        // shown the row at all (`whereTextVisibleTo()`).
        $this->actingAs($colleague)
            ->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertSee('Analista Meta');
    }

    /**
     * A received message and a note have no receipt — the badge must not show up
     * invented on them.
     */
    public function test_it_shows_no_receipt_for_an_incoming_message(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->incoming($customer, $user, 'Quero saber o preço');

        $response = $this->get(route('customers.show', $customer))->customerPanel()->assertOk();

        $response->assertSee('Quero saber o preço');
        $response->assertDontSee('Entregue');
        $response->assertDontSee('Lida');
    }

    public function test_the_most_recent_interaction_comes_first(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Joana');

        $this->message($customer, 'A mais antiga', MessageStatus::Delivered, occurredAt: now()->subDays(2));
        $this->message($customer, 'A mais recente', MessageStatus::Delivered, occurredAt: now());

        $content = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        $this->assertLessThan(
            strpos($content, 'A mais antiga'),
            strpos($content, 'A mais recente'),
        );
    }

    /**
     * The screen is new, and isolation is what must not fail on it: a customer
     * from another organization must not be findable even by direct URL.
     */
    public function test_a_customer_from_another_organization_is_not_reachable(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $theirCustomer = $this->customer($stranger, 'De outra organização');

        $this->signIn();

        $this->get(route('customers.show', $theirCustomer))->assertNotFound();
    }

    public function test_the_list_only_shows_customers_of_the_current_organization(): void
    {
        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->customer($stranger, 'De outra organização');

        $user = $this->signIn();
        $this->customer($user, 'Da minha organização');

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertSee('Da minha organização')
            ->assertDontSee('De outra organização');
    }

    public function test_the_list_can_be_filtered_by_name(): void
    {
        $user = $this->signIn();
        $this->customer($user, 'Joana');
        $this->customer($user, 'Zebulom Quixabeira');

        $this->get(route('customers.index', ['filter' => ['search' => 'joa']]))
            ->assertOk()
            ->assertSee('Joana')
            ->assertDontSee('Zebulom Quixabeira');
    }

    /**
     * The same rule the assistant follows: an accent is not part of the
     * question. It works in both directions, because the record is as likely to
     * be the one written without the accent — half the names in a pipeline came
     * from a phone's address book.
     */
    /**
     * The customer who must not match carries a name Faker never produces:
     * the signed-in user's random name is in the header, and "Ricardo" there
     * made `assertDontSee` fail now and then.
     */
    public function test_the_filter_ignores_accents_in_both_directions(): void
    {
        $user = $this->signIn();
        $this->customer($user, 'Sônia Souza');
        $this->customer($user, 'Conceicao Dias');
        $this->customer($user, 'Zebulom Quixabeira');

        $this->get(route('customers.index', ['filter' => ['search' => 'sonia']]))
            ->assertOk()
            ->assertSee('Sônia Souza')
            ->assertDontSee('Zebulom Quixabeira');

        $this->get(route('customers.index', ['filter' => ['search' => 'conceição']]))
            ->assertOk()
            ->assertSee('Conceicao Dias')
            ->assertDontSee('Zebulom Quixabeira');
    }

    /**
     * `%` is a wildcard in LIKE and a search box is where somebody types one.
     * Unescaped, this listed the whole pipeline instead of nobody.
     */
    public function test_a_wildcard_typed_into_the_filter_is_searched_for_literally(): void
    {
        $user = $this->signIn();
        $this->customer($user, 'Zebulom Quixabeira');

        $this->get(route('customers.index', ['filter' => ['search' => '%']]))
            ->assertOk()
            ->assertDontSee('Zebulom Quixabeira');
    }

    /**
     * Same route, JSON on AJAX — and the slot has to come filtered, otherwise
     * applying a filter and then saving something would return the whole list.
     */
    public function test_the_filtered_list_comes_back_as_a_slot_on_ajax(): void
    {
        $user = $this->signIn();
        $this->customer($user, 'Joana');
        $this->customer($user, 'Ricardo');

        $response = $this->getJson(route('customers.index', ['filter' => ['search' => 'joa']]))->assertOk();

        $slot = $response->json('updatableSlots.0');

        $this->assertSame('customers-list-slot', $slot['id']);
        $this->assertStringContainsString('Joana', $slot['content']);
        $this->assertStringNotContainsString('Ricardo', $slot['content']);
    }

    /**
     * "Aguardando você" — nobody replied since their last WhatsApp message
     * came in. A customer whose last message went out (or who has none at
     * all) is not waiting on anyone.
     */
    public function test_a_customer_whose_last_message_came_in_shows_up_as_awaiting(): void
    {
        $user = $this->signIn();
        $waiting = $this->customer($user, 'Nexa Consultoria');
        $answered = $this->customer($user, 'Grupo Bittencourt');

        Interaction::withoutGlobalScopes()->create([
            'organization_id' => $waiting->organization_id,
            'customer_id' => $waiting->id,
            'user_id' => $waiting->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Vou confirmar com o financeiro',
            'occurred_at' => now(),
            'metadata' => ['direction' => 'in'],
        ]);

        $this->message($answered, 'Perfeito, obrigado', MessageStatus::Delivered);

        $content = $this->get(route('customers.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Aguardando você', $content);
        $this->assertLessThan(
            strpos($content, 'Grupo Bittencourt'),
            strpos($content, 'Nexa Consultoria'),
        );
    }

    public function test_a_customer_with_no_interactions_does_not_count_as_awaiting(): void
    {
        $user = $this->signIn();
        $this->customer($user, 'Sem histórico');

        $content = $this->get(route('customers.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Aguardando você', $content);
    }

    public function test_the_awaiting_group_orders_the_longest_wait_first(): void
    {
        $user = $this->signIn();
        $recent = $this->customer($user, 'Esperando há pouco');
        $overdue = $this->customer($user, 'Esperando há dias');

        Interaction::withoutGlobalScopes()->create([
            'organization_id' => $recent->organization_id,
            'customer_id' => $recent->id,
            'user_id' => $recent->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Oi',
            'occurred_at' => now()->subHour(),
            'metadata' => ['direction' => 'in'],
        ]);
        Interaction::withoutGlobalScopes()->create([
            'organization_id' => $overdue->organization_id,
            'customer_id' => $overdue->id,
            'user_id' => $overdue->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Oi',
            'occurred_at' => now()->subDays(3),
            'metadata' => ['direction' => 'in'],
        ]);

        $content = $this->get(route('customers.index'))->assertOk()->getContent();

        $this->assertLessThan(
            strpos($content, 'Esperando há pouco'),
            strpos($content, 'Esperando há dias'),
        );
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

    /**
     * A message the customer sent, attributed the way RecordWhatsAppEvent
     * attributes one: `user_id` is the salesperson who owns the number, on both
     * directions.
     */
    private function incoming(Customer $customer, User $seller, string $content): Interaction
    {
        return $this->directed($customer, $seller, $content, 'in');
    }

    private function outgoing(Customer $customer, User $seller, string $content): Interaction
    {
        return $this->directed($customer, $seller, $content, 'out');
    }

    private function directed(Customer $customer, User $seller, string $content, string $direction): Interaction
    {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => now(),
            'metadata' => ['direction' => $direction],
        ]);
    }

    private function message(
        Customer $customer,
        string $content,
        MessageStatus $status,
        ?string $error = null,
        ?\DateTimeInterface $occurredAt = null,
    ): Interaction {
        // Sent from the line of whoever the customer belongs to — the viewer in
        // every test here. A message with no owner shows its words to nobody
        // (`Interaction::textVisibleTo()`).
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $occurredAt ?? now(),
            'metadata' => [
                'direction' => 'out',
                'wa_message_id' => 'wamid.'.uniqid(),
                'wa_status' => $status->value,
                'wa_status_at' => now()->toIso8601String(),
                'wa_error' => $error,
            ],
        ]);
    }
}
