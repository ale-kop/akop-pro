<?php

namespace Tests\Feature;

use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\View\Components\Whatsapp\ConnectCard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

class WhatsAppDemoTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp', [
            'graph_url' => 'https://graph.facebook.com',
            'graph_version' => 'v23.0',
            'token' => 'test-token',
            'waba_id' => '1111',
            'phone_number_id' => '2222',
            'app_id' => 'app-id',
            'app_secret' => 'app-secret',
        ]);

        // Patterns unmatched in Http::fake would really go out to the Graph API.
        Http::preventStrayRequests();
    }

    /**
     * The evidence screen operates the *platform's* credentials, not the
     * customer's: sending from there spends AKOP Pro's number. A salesperson
     * does not get in.
     */
    public function test_a_salesperson_cannot_reach_the_evidence_screen(): void
    {
        $this->assertTheEvidenceScreenIsNotThere(User::factory()->create());
    }

    /**
     * Nor an organization's administrator: the screen spends AKOP Pro's number,
     * not theirs, and they connect their own in `/organization`. A 404 rather
     * than a 403, and no link in the navigation — the same as `/components`.
     */
    public function test_an_admin_cannot_reach_the_evidence_screen_or_see_its_link(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertTheEvidenceScreenIsNotThere($admin);

        $this->actingAs($admin)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertDontSee(route('whatsapp.demo.index').'"', false);
    }

    public function test_the_superadmin_sees_the_link_in_the_navigation(): void
    {
        Http::fake();

        $this->actingAs($this->superadmin())
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee(route('whatsapp.demo.index').'"', false);
    }

    public function test_it_sends_a_text_message_through_the_cloud_api(): void
    {
        Http::fake([
            '*/2222/messages' => Http::response([
                'messages' => [['id' => 'wamid.TEST']],
            ]),
        ]);

        $response = $this->actingAs($this->superadmin())
            ->postJson(route('whatsapp.demo.messages.store'), [
                'to' => '+55 20 98888-0001',
                'body' => 'Olá do AKOP Pro',
            ]);

        $response->assertOk();
        $response->assertJsonPath('updatableSlots.0.id', 'whatsapp-api-log-slot');
        $this->assertStringContainsString('wamid.TEST', $response->json('message'));

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://graph.facebook.com/v23.0/2222/messages'
                && $request['to'] === '5520988880001'
                && $request['type'] === 'text'
                && $request['text']['body'] === 'Olá do AKOP Pro';
        });
    }

    public function test_it_creates_a_message_template_with_examples_for_placeholders(): void
    {
        Http::fake([
            // No query string: matches the creation POST, not the listing GET.
            'https://graph.facebook.com/v23.0/1111/message_templates' => Http::response([
                'id' => '3333',
                'status' => 'PENDING',
            ]),
            '*' => Http::response(['data' => []]),
        ]);

        $response = $this->actingAs($this->superadmin())
            ->postJson(route('whatsapp.demo.templates.store'), [
                'name' => 'akop_pro_boas_vindas',
                'language' => 'pt_BR',
                'category' => 'UTILITY',
                'body' => 'Olá, {{1}}! Seu cadastro está ativo.',
                'example' => 'Ana',
            ]);

        $response->assertOk();
        $response->assertJsonPath('updatableSlots.0.id', 'whatsapp-templates-slot');

        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST') {
                return false;
            }

            return $request->url() === 'https://graph.facebook.com/v23.0/1111/message_templates'
                && $request['components'][0]['example']['body_text'] === [['Ana']];
        });
    }

    public function test_it_surfaces_the_meta_error_message(): void
    {
        Http::fake([
            '*/messages' => Http::response([
                'error' => ['message' => 'Recipient phone number not in allowed list'],
            ], 400),
        ]);

        $response = $this->actingAs($this->superadmin())
            ->postJson(route('whatsapp.demo.messages.store'), [
                'to' => '+55 20 98888-0001',
                'body' => 'Olá',
            ]);

        $response->assertStatus(400);
        $response->assertJsonPath('message', 'Recipient phone number not in allowed list');
    }

    public function test_the_demo_screen_lists_templates_from_the_waba(): void
    {
        Http::fake([
            '*/message_templates*' => Http::response([
                'data' => [[
                    'name' => 'akop_pro_boas_vindas',
                    'status' => 'APPROVED',
                    'category' => 'UTILITY',
                    'language' => 'pt_BR',
                ]],
            ]),
        ]);

        $response = $this->actingAs($this->superadmin())
            ->get(route('whatsapp.demo.index'));

        $response->assertOk();
        $response->assertSee('akop_pro_boas_vindas');
        $response->assertSee('APPROVED');
    }

    /**
     * The message log is what proves the whole loop works: a real message the
     * webhook already recorded (see WhatsAppWebhookTest for that side) shows up
     * on the evidence screen without anyone touching the database by hand.
     */
    public function test_the_message_log_lists_captured_whatsapp_messages(): void
    {
        Http::fake();

        $admin = $this->superadmin();
        $customer = $this->customer($admin, 'Joana');

        Interaction::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $admin->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'Quero saber o preço',
            'occurred_at' => now(),
            'metadata' => ['direction' => 'in'],
        ]);

        $response = $this->actingAs($admin)->get(route('whatsapp.demo.index'));

        $response->assertOk();
        $response->assertSee('Joana');
        $response->assertSee('Quero saber o preço');
        $response->assertSee('Recebida');
    }

    public function test_the_message_log_can_be_polled_for_new_messages(): void
    {
        Http::fake();

        $admin = $this->superadmin();
        $customer = $this->customer($admin, 'Joana');

        Interaction::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $admin->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'Recebi o pedido, obrigado!',
            'occurred_at' => now(),
            'metadata' => ['direction' => 'out'],
        ]);

        $response = $this->actingAs($admin)->getJson(route('whatsapp.demo.messages.log'));

        $response->assertOk();
        $response->assertJsonPath('updatableSlots.0.id', 'whatsapp-message-log-slot');
        $this->assertStringContainsString('Recebi o pedido, obrigado!', $response->json('updatableSlots.0.content'));
        $this->assertStringContainsString('Enviada', $response->json('updatableSlots.0.content'));
    }

    /**
     * With no decision on record the button is born disabled: what unlocks the
     * connection is the server, not the JS. Meta's import window is 24h from the
     * onboarding and does not reopen — there is no asking later.
     */
    public function test_the_connect_button_stays_disabled_until_the_history_is_decided(): void
    {
        Http::fake();
        config()->set('services.whatsapp.signup_config_id', 'config-id');

        $response = $this->actingAs($this->pairedAdmin())
            ->get(route('whatsapp.demo.index'))
            ->assertOk()
            ->assertSee('Antes de conectar: importar as conversas que já existem no celular?')
            ->assertSee('Escolha uma das opções para liberar o botão Conectar.')
            // The endpoint travels inside `data-ak-wa-signup`, which is JSON —
            // and json_encode escapes the slashes, so the route does not appear
            // literally.
            ->assertSee('whatsapp-history');

        $this->assertMatchesRegularExpression(
            '/<button[^>]*data-ak-wa-signup-start[^>]*\sdisabled\b/',
            $response->getContent(),
        );
    }

    /**
     * With the decision already made, connecting is a single click — and the
     * screen says what will happen, who decided and when, without opening
     * another screen.
     */
    public function test_the_connect_button_opens_once_the_decision_is_recorded(): void
    {
        Http::fake();
        config()->set('services.whatsapp.signup_config_id', 'config-id');

        $admin = $this->pairedAdmin(['name' => 'Ana Admin']);

        $this->actingAs($admin)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => true])
            ->assertOk();

        $response = $this->actingAs($admin)
            ->get(route('whatsapp.demo.index'))
            ->assertOk()
            ->assertSee('Decisão registrada por')
            ->assertSee('Ana Admin')
            ->assertDontSee('Escolha uma das opções para liberar o botão Conectar.')
            // There at all — without it, "not disabled" below holds for a
            // button that was never rendered.
            ->assertSee('data-ak-wa-signup-start', false);

        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*data-ak-wa-signup-start[^>]*\sdisabled\b/',
            $response->getContent(),
        );
    }

    /**
     * The same decision is editable in `/organization`, and nothing stops both
     * screens from being open at once. Without a re-read, the card would show the
     * old choice — and it is while looking at it that the admin clicks
     * Conectar.
     */
    public function test_the_connect_card_can_be_refetched_after_a_change_elsewhere(): void
    {
        Http::fake();
        config()->set('services.whatsapp.signup_config_id', 'config-id');

        $admin = $this->pairedAdmin(['name' => 'Ana Admin']);

        // The other tab decides.
        $this->actingAs($admin)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => true])
            ->assertOk();

        // This one regains focus and restores the card from the database.
        $slots = $this->actingAs($admin)
            ->getJson(route('organization.history-import.show'))
            ->assertOk()
            ->json('updatableSlots');

        // Every card showing the decision comes back; this screen's is one.
        $card = collect($slots)->firstWhere('id', ConnectCard::SLOT_ID);

        $this->assertNotNull($card);
        $this->assertStringContainsString('Decisão registrada por', $card['content']);
        $this->assertStringContainsString('Ana Admin', $card['content']);
        $this->assertStringContainsString('data-ak-wa-signup-start', $card['content']);
        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*data-ak-wa-signup-start[^>]*\sdisabled\b/',
            $card['content'],
        );
    }

    /**
     * The card carries the Embedded Signup configuration id, and only an admin
     * reaches the screen that uses it.
     */
    public function test_only_an_admin_can_refetch_the_connect_card(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->manager()->create())
            ->getJson(route('organization.history-import.show'))
            ->assertForbidden();

        $this->actingAs(User::factory()->create())
            ->getJson(route('organization.history-import.show'))
            ->assertForbidden();
    }

    /**
     * With an expired token the screen used to open by redirecting to itself —
     * each load called the Graph API again and the browser cut it off with
     * ERR_TOO_MANY_REDIRECTS. It has to open and explain how to reconnect.
     */
    public function test_the_demo_screen_explains_an_expired_token_instead_of_redirecting_to_itself(): void
    {
        Http::fake([
            '*/message_templates*' => Http::response([
                'error' => [
                    'message' => 'Error validating access token: Session has expired',
                    'code' => 190,
                ],
            ], 401),
        ]);

        $response = $this->actingAs($this->superadmin())
            ->get(route('whatsapp.demo.index'));

        $response->assertOk();
        $response->assertSee('O token do WhatsApp expirou ou foi revogado');
        $response->assertSee('Session has expired', false);
        $response->assertSee('php artisan config:clear');
    }

    public function test_the_demo_screen_still_opens_when_the_api_fails_for_another_reason(): void
    {
        Http::fake([
            '*/message_templates*' => Http::response([
                'error' => ['message' => 'Unsupported get request', 'code' => 100],
            ], 400),
        ]);

        $response = $this->actingAs($this->superadmin())
            ->get(route('whatsapp.demo.index'));

        $response->assertOk();
        $response->assertSee('A Cloud API recusou a chamada');
        $response->assertSee('Não foi possível ler os modelos: Unsupported get request', false);
    }

    private function customer(User $owner, string $name): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'created_by' => $owner->id,
            'name' => $name,
        ]);
    }

    /**
     * An administrator with a paired handset: the connect button is offered
     * only to somebody whose own login handset the line can be checked
     * against.
     */
    private function pairedAdmin(array $attributes = []): User
    {
        return $this->superadmin($attributes + [
            'whatsapp_number' => '5520988880001',
            'whatsapp_verified_at' => now(),
        ]);
    }

    /**
     * Both halves `User::isSuperadmin()` reads: the flag and an address on the
     * support domain.
     */
    private function superadmin(array $attributes = []): User
    {
        config(['akop.superadmin_domains' => ['akop.pro']]);

        $user = User::factory()->admin()->create($attributes + ['email' => 'suporte'.uniqid().'@akop.pro']);

        $user->forceFill(['is_superadmin' => true])->save();

        return $user;
    }

    private function assertTheEvidenceScreenIsNotThere(User $user): void
    {
        Http::fake();

        $this->actingAs($user)->get(route('whatsapp.demo.index'))->assertNotFound();

        $this->actingAs($user)
            ->postJson(route('whatsapp.demo.messages.store'), [
                'to' => '+55 20 98888-0001',
                'body' => 'Olá',
            ])
            ->assertNotFound();

        $this->actingAs($user)
            ->postJson(route('whatsapp.demo.log.clear'))
            ->assertNotFound();

        Http::assertNothingSent();
    }
}
