<?php

namespace Tests\Feature;

use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\View\Components\Customers\ContactActions;
use App\View\Components\Customers\CustomerList;
use App\View\Components\Customers\IdentityBar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The customer palette's preview pane (contact, deals and the conversation
 * read's summary of the highlighted row), the customer's content in the side panel
 * the palette opens — the same content as `customers.show` — and the inline
 * editing of registration data that both post to.
 */
class CustomerControllerTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * Pinned instead of inherited from `.env`: the assistant's number is
     * refused as a customer's, and a developer whose local number happens to
     * be the one a test types would watch that test fail for a reason nothing
     * on screen explains.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.whatsapp.assistant.number' => '5520900000000']);
    }

    /**
     * The preview says who somebody is and never what to do about them.
     *
     * It renders on every row the highlight crosses, and the advice is a model call against the
     * live record — so it belongs on the customer's own screen, one click
     * further in, where asking for it is a decision somebody made. The
     * old-shape keys are fed in deliberately: they can still sit in the column,
     * and a renderer that falls back to them puts frozen advice back on the
     * busiest screen in the app.
     */
    public function test_the_preview_shows_who_the_customer_is_and_no_advice(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['whatsapp_number' => '20999998888', 'email' => 'contato@nexa.example']);

        ConversationInsight::create([
            'organization_id' => $user->organization_id,
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => [
                'summary' => 'Avaliando o plano anual há três semanas.',
                'topics' => ['Plano anual'],
                'open_context' => ['next_action' => 'Confirmar com Marina na quinta-feira.'],
            ],
        ]);

        $response = $this->getJson(route('customers.preview', $customer))->assertOk();

        $content = $response->json('content');
        $this->assertStringContainsString('20999998888', $content);
        $this->assertStringContainsString('contato@nexa.example', $content);
        $this->assertStringContainsString('Avaliando o plano anual há três semanas.', $content);
        $this->assertStringContainsString('Plano anual', $content);
        $this->assertStringNotContainsString('Confirmar com Marina na quinta-feira.', $content);
        // Its button opens the customer the way the row does, with the page
        // itself as the address for a new tab.
        $this->assertStringContainsString('data-ak-panel-url="'.route('customers.panel', $customer).'"', $content);
        $this->assertStringContainsString(route('customers.show', $customer), $content);
    }

    public function test_the_preview_handles_a_customer_with_no_read_yet(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        $content = $this->getJson(route('customers.preview', $customer))->assertOk()->json('content');

        $this->assertStringContainsString('Ainda não sabemos quem é esse cliente.', $content);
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

        $this->getJson(route('customers.preview', $stranger))->assertNotFound();
    }

    /**
     * Read-only: the pane is redrawn on every row the highlight crosses, so an
     * edit started in it would be lost to the next arrow press. An empty
     * channel still shows, as a dash.
     */
    public function test_the_preview_shows_every_contact_channel_and_edits_none(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['whatsapp_number' => '5520999998888', 'email' => null]);

        $content = $this->getJson(route('customers.preview', $customer))->assertOk()->json('content');

        $this->assertStringContainsString('5520999998888', $content);
        $this->assertStringContainsString('E-mail', $content);
        $this->assertStringNotContainsString('data-ak-inline-edit', $content);
        $this->assertStringNotContainsString('name="email"', $content);
    }

    /** The page and the panel are one piece of content, editable alike. */
    public function test_the_customers_content_offers_the_registration_fields_on_the_page_and_in_the_panel(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['whatsapp_number' => null, 'linkedin_url' => null]);

        foreach ([
            $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent(),
            $this->getJson(route('customers.panel', $customer))->assertOk()->json('content'),
        ] as $content) {
            $this->assertStringContainsString('name="whatsapp_number"', $content);
            $this->assertStringContainsString('name="linkedin_url"', $content);
            $this->assertStringContainsString('name="name"', $content);
            $this->assertStringContainsString(route('customers.update', $customer), $content);
        }
    }

    /**
     * The phone fields are masked on both screens that edit them. The
     * WhatsApp one keeps the country code (`whatsapp`, not `phone`): the column
     * is what the webhook matches Meta's numbers against, and a mask that drew
     * "(20) 99999-8888" would invite saving it without the 55.
     */
    public function test_the_phone_fields_carry_their_masks_on_both_screens(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        foreach ([
            $this->getJson(route('customers.panel', $customer))->assertOk()->json('content'),
            $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent(),
        ] as $content) {
            $this->assertMatchesRegularExpression('/name="whatsapp_number"[^>]*data-ak-mask="whatsapp"/', $content);
            $this->assertMatchesRegularExpression('/name="phone"[^>]*data-ak-mask="phone"/', $content);
        }
    }

    /** The cargo is registration data like any other, and the customer's content is where it is corrected. */
    public function test_the_profile_page_offers_the_cargo(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['job_title' => null]);

        $content = $this->get(route('customers.show', $customer))->customerPanel()->assertOk()->getContent();

        $this->assertStringContainsString('name="job_title"', $content);
    }

    public function test_it_saves_the_cargo_and_lets_it_be_cleared(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['job_title' => 'Head de Growth'])
            ->assertOk();

        $this->assertSame('Head de Growth', $customer->refresh()->job_title);

        // Blank comes back as null rather than an empty string: `filled()` is
        // what every reader of this column asks, and '' would answer yes.
        $this->patchJson(route('customers.update', $customer), ['job_title' => ''])
            ->assertOk();

        $this->assertNull($customer->refresh()->job_title);
    }

    public function test_it_saves_one_field_without_touching_the_others(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['email' => 'antigo@nexa.example']);

        $this->patchJson(route('customers.update', $customer), ['email' => 'novo@nexa.example'])
            ->assertOk()
            ->assertJsonPath('inlineValue', 'novo@nexa.example');

        $customer->refresh();

        $this->assertSame('novo@nexa.example', $customer->email);
        $this->assertSame('Fulano de Tal', $customer->name);
    }

    /**
     * A save answers with the field and nothing else. The preview panel used
     * to ask for the customer list back (`list=1`), since it was open on top
     * of it; the palette on /customers now redraws its own list when the panel
     * closes, and the dialog's is drawn fresh on each opening.
     *
     * What does come back is the panel's own header and the chat link beside
     * the name, which repeat the field just saved (CustomerIdentityBarTest).
     */
    public function test_a_save_renders_no_list(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        $slots = $this->patchJson(route('customers.update', ['customer' => $customer, 'list' => 1]), ['name' => 'Renomeado'])
            ->assertOk()
            ->assertJsonPath('inlineValue', 'Renomeado')
            ->json('updatableSlots');

        $this->assertSame(
            [IdentityBar::SLOT_ID, ContactActions::SLOT_ID],
            array_column($slots, 'id'),
        );
        $this->assertNotContains(CustomerList::SLOT_ID, array_column($slots, 'id'));
    }

    public function test_it_empties_a_field_that_is_saved_blank(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['email' => 'antigo@nexa.example']);

        $this->patchJson(route('customers.update', $customer), ['email' => ''])->assertOk();

        $this->assertNull($customer->refresh()->email);
    }

    public function test_it_refuses_a_name_saved_blank(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['name' => ' '])
            ->assertStatus(422);

        $this->assertSame('Fulano de Tal', $customer->refresh()->name);
    }

    /**
     * The number is the key the webhook resolves an inbound message against,
     * so what gets stored is the shape `RecordWhatsAppEvent` writes — not the
     * shape a person types.
     */
    public function test_it_normalizes_a_whatsapp_number_before_saving_it(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '+55 (20) 98765-4321'])
            ->assertOk()
            ->assertJsonPath('inlineValue', '5520987654321');

        $this->assertSame('5520987654321', $customer->refresh()->whatsapp_number);
    }

    public function test_it_refuses_a_number_that_is_not_a_dialable_one(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '99427'])
            ->assertStatus(422);

        $this->assertNull($customer->refresh()->whatsapp_number);
    }

    /**
     * Two customers on one line is what the webhook cannot resolve: it takes
     * the first row it finds and the conversation lands on the wrong record.
     *
     * The ninth digit is the case a plain unique index would miss — Meta sends
     * the same Brazilian mobile both ways, so both spellings are the same line.
     */
    public function test_it_refuses_a_whatsapp_number_another_customer_already_has(): void
    {
        $user = $this->signIn();
        $this->customer($user, ['name' => 'Já cadastrado', 'whatsapp_number' => '5520987654321']);
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '552087654321'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Outro cliente já está cadastrado com este número de WhatsApp.');

        $this->assertNull($customer->refresh()->whatsapp_number);
    }

    public function test_it_accepts_the_number_the_customer_already_has(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, ['whatsapp_number' => '5520987654321']);

        $this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '5520987654321'])
            ->assertOk();

        $this->assertSame('5520987654321', $customer->refresh()->whatsapp_number);
    }

    /**
     * The guard `RecordWhatsAppEvent::isOurOwnNumber()` applies on the way in,
     * applied again where somebody could type it by hand.
     */
    public function test_it_refuses_the_assistants_own_number(): void
    {
        config(['services.whatsapp.assistant.number' => '5520988887777']);

        $user = $this->signIn();
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '552088887777'])
            ->assertStatus(422);

        $this->assertNull($customer->refresh()->whatsapp_number);
    }

    /**
     * A colleague is not a lead. The handset is `users.whatsapp_number`, the
     * number a salesperson paired with the assistant.
     */
    public function test_it_refuses_a_teammates_paired_handset(): void
    {
        $user = $this->signIn();
        User::factory()->create([
            'organization_id' => $user->organization_id,
            'whatsapp_number' => '5520987654321',
            'whatsapp_verified_at' => now(),
        ]);
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '552087654321'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este número é o de um vendedor da equipe, não o de um cliente.');

        $this->assertNull($customer->refresh()->whatsapp_number);
    }

    /**
     * The organization's own business number, as Meta spells it — formatted,
     * which is why this one cannot be compared by an index.
     */
    public function test_it_refuses_a_number_of_the_organization_itself(): void
    {
        $user = $this->signIn();
        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'waba_id' => '9911',
            'access_token' => 'token',
        ]);
        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'whatsapp_account_id' => $account->id,
            'phone_number_id' => '9922',
            'display_phone_number' => '+55 20 98765-4321',
        ]);
        $customer = $this->customer($user);

        $this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '5520987654321'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este é um número de WhatsApp da organização, não o de um cliente.');

        $this->assertNull($customer->refresh()->whatsapp_number);
    }

    /**
     * A seller in *another* organization is a legitimate customer here —
     * answering otherwise would drop real conversations and leak that the
     * number exists somewhere else.
     */
    public function test_it_accepts_a_number_paired_by_someone_in_another_organization(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'whatsapp_number' => '5520987654321',
            'whatsapp_verified_at' => now(),
        ]);

        $this->actingAs($user)
            ->patchJson(route('customers.update', $customer), ['whatsapp_number' => '5520987654321'])
            ->assertOk();

        $this->assertSame('5520987654321', $customer->refresh()->whatsapp_number);
    }

    /**
     * The whole cross-organization scenario at once, because it is the one a
     * guard on the wrong scope would break silently.
     *
     * João pays for AKOP Pro, connected his line through Coexistence (so it is
     * his organization's *business* number) and paired it with the assistant
     * (so it is also his handset). None of that makes him any less of a
     * customer of a salesperson at another company, who has to be able to
     * register him by that same number.
     */
    public function test_a_number_that_is_another_organizations_own_line_is_still_a_customer_here(): void
    {
        $seller = $this->signIn();
        $customer = $this->customer($seller, ['name' => 'João']);

        $joao = User::factory()->create([
            'organization_id' => Organization::factory()->create(['slug' => 'empresa-do-joao']),
            'whatsapp_number' => '5520987770000',
            'whatsapp_verified_at' => now(),
        ]);
        $joaosAccount = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $joao->organization_id,
            'user_id' => $joao->id,
            'waba_id' => '7711',
            'access_token' => 'token-do-joao',
        ]);
        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $joao->organization_id,
            'whatsapp_account_id' => $joaosAccount->id,
            'user_id' => $joao->id,
            'phone_number_id' => '7722',
            'display_phone_number' => '+55 20 98777-0000',
        ]);

        $this->actingAs($seller)
            ->patchJson(route('customers.update', $customer), ['whatsapp_number' => '5520987770000'])
            ->assertOk();

        $this->assertSame('5520987770000', $customer->refresh()->whatsapp_number);
    }

    public function test_it_refuses_to_edit_a_customer_from_another_organization(): void
    {
        $this->signIn();
        $otherOwner = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $stranger = Customer::withoutGlobalScopes()->create([
            'organization_id' => $otherOwner->organization_id,
            'assigned_to' => $otherOwner->id,
            'created_by' => $otherOwner->id,
            'name' => 'Fora da organização',
        ]);

        $this->patchJson(route('customers.update', $stranger), ['name' => 'Renomeado'])->assertNotFound();

        // Back inside the stranger's tenant, or the policy answers "gone" and
        // the assertion would pass for the wrong reason.
        Tenancy::useId($otherOwner->organization_id);

        $this->assertSame('Fora da organização', $stranger->refresh()->name);
    }

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);

        return $user;
    }

    private function customer(User $owner, array $attributes = []): Customer
    {
        return Customer::withoutGlobalScopes()->create(array_merge([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => 'Fulano de Tal',
        ], $attributes));
    }
}
