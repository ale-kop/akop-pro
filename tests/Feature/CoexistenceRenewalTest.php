<?php

namespace Tests\Feature;

use App\Actions\WhatsApp\ClaimNumberForSeller;
use App\Enums\UserRole;
use App\Jobs\ImportWhatsAppBusinessAppData;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Models\WhatsappSignupSession;
use App\Support\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesWhatsAppGraph;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What is left of Meta's Embedded Signup: renewing a line already connected
 * through Coexistence. A new number connects through the direct connection (owner,
 * 2026-11-28), and hiding the button would not have removed the door, so the
 * server holds it (`ConnectWhatsappAccount::guardOnlyRenewals()`).
 *
 * Renewing is an administrator's, or the line's own holder's from their home,
 * always through a session (`WhatsappAccountPolicy::renew`). The loginless
 * signed page that used to let a salesperson connect without signing in is
 * gone, with the mail that carried it: every account signs in from its handset.
 */
class CoexistenceRenewalTest extends TestCase
{
    use FakesWhatsAppGraph, RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The concern's own setUp replaces `services.whatsapp` wholesale, and
        // runs inside parent::setUp() — so the config below comes after it.
        $this->fakeGraph();

        config()->set('services.whatsapp.signup_config_id', 'SIGNUP-CONFIG');
    }

    // ------------------------------------------------------ only renewals

    /**
     * The rule the screens follow, held where the requests land: an
     * administrator connecting a number nothing here reads is refused before
     * anything is kept — no token, no number, no webhook, no import spending
     * the 24-hour window — and told where a number connects now.
     */
    public function test_a_new_number_is_refused_before_anything_is_kept(): void
    {
        Queue::fake();

        $this->actingAs($this->admin())
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'META-CODE'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'só para reconectar')
                && str_contains($message, 'Conecte o seu WhatsApp pelo AKOP Pro')
                && str_contains($message, 'Business Platform'));

        $this->assertSame(0, WhatsappAccount::withoutGlobalScopes()->count());
        $this->assertSame(0, WhatsappNumber::withoutGlobalScopes()->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'subscribed_apps'));
        Queue::assertNotPushed(ImportWhatsAppBusinessAppData::class);
    }

    public function test_renewing_a_waba_on_record_is_allowed(): void
    {
        $admin = $this->admin();
        $this->alreadyConnected($admin);

        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'META-CODE'])
            ->assertOk()
            ->assertJsonPath('type', 'success');
    }

    /**
     * A line this organization reads, that Meta now reports under another
     * WABA, is the same line renewed — not a new number.
     */
    public function test_a_line_already_read_here_is_a_renewal_under_any_waba(): void
    {
        $admin = $this->admin();
        WhatsappNumber::create([
            'whatsapp_account_id' => WhatsappAccount::create(['user_id' => $admin->id, 'waba_id' => 'WABA-ANTIGA', 'access_token' => 't'])->id,
            'user_id' => $admin->id,
            'phone_number_id' => 'PN-ANTIGO',
            'display_phone_number' => '+55 20 98888-0001',
        ]);

        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'META-CODE'])
            ->assertOk();
    }

    /**
     * The App Review evidence screen demonstrates Embedded Signup on AKOP Pro's
     * own organization, so the superadmin is the one person who may still
     * connect a number this way.
     */
    public function test_the_superadmin_may_still_connect_for_app_review(): void
    {
        config(['akop.superadmin_domains' => ['akop.pro']]);

        $admin = $this->admin();
        $admin->forceFill(['email' => 'suporte@akop.pro', 'email_verified_at' => now(), 'is_superadmin' => true])->save();

        $this->actingAs($admin->fresh())
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'META-CODE'])
            ->assertOk();
    }

    // ------------------------------------------------- who may renew

    /**
     * The holder of a line renews it from their own home, through the
     * session-backed endpoint — the one the setup flow renders for them.
     */
    public function test_a_salesperson_renews_their_own_line(): void
    {
        $seller = $this->sellerWithALine();

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'META-CODE'])
            ->assertOk()
            ->assertJsonPath('reload', 1);

        $this->assertSame('token-do-cliente', WhatsappAccount::firstWhere('waba_id', self::WABA)->access_token);
    }

    /** Holding no line, a salesperson has nothing to renew. */
    public function test_a_salesperson_with_no_line_is_refused(): void
    {
        $seller = $this->seller();

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'META-CODE'])
            ->assertForbidden();

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.session'), ['payload' => ['event' => 'CANCEL']])
            ->assertForbidden();

        Http::assertNothingSent();
    }

    /**
     * Holding one line reaches no other: the line renewed is still the
     * holder's own handset, refused afterwards for any other number.
     */
    public function test_holding_a_line_renews_only_that_line(): void
    {
        Queue::fake();

        $seller = $this->sellerWithALine();

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'META-CODE',
                'session' => ['event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', 'phone_number_id' => '3333'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, '+55 20 98888-0002'));

        $this->assertSame('token-antigo', WhatsappAccount::firstWhere('waba_id', self::WABA)->access_token);
        Queue::assertNotPushed(ImportWhatsAppBusinessAppData::class);
    }

    /** The session record names whoever had the popup open. */
    public function test_the_session_record_names_the_holder(): void
    {
        $seller = $this->sellerWithALine();

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.session'), ['payload' => ['event' => 'CANCEL', 'current_step' => 'WABA_SELECTION']])
            ->assertStatus(202);

        $this->assertSame($seller->id, WhatsappSignupSession::firstOrFail()->user_id);
    }

    /** The history gate belongs to the server, not to the disabled button. */
    public function test_renewing_is_refused_before_the_history_is_decided(): void
    {
        $seller = $this->sellerWithALine(decided: false);

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'META-CODE'])
            ->assertStatus(422);

        $this->assertSame('token-antigo', WhatsappAccount::firstWhere('waba_id', self::WABA)->access_token);
    }

    /**
     * The regression the line rule closes: a connection used to bind the
     * number it connected as the login handset. The claim writes whose the
     * line is and nothing else, even handed a number that is not theirs.
     */
    public function test_a_connection_never_rewrites_the_login_handset(): void
    {
        $seller = $this->sellerWithALine();

        WhatsappNumber::create([
            'whatsapp_account_id' => WhatsappAccount::firstWhere('waba_id', self::WABA)->id,
            'phone_number_id' => '3333',
            'display_phone_number' => '+55 20 98888-0002',
        ]);

        app(ClaimNumberForSeller::class)->handle($seller, '3333');

        $this->assertSame(self::HANDSET, $seller->fresh()->whatsapp_number);
    }

    // --------------------------------------------- the loginless page, gone

    public function test_the_loginless_page_and_the_link_mail_are_gone(): void
    {
        $seller = $this->seller();
        $admin = User::factory()->admin()->create(['organization_id' => $seller->organization_id]);
        Tenancy::forget();

        $this->get("/conectar-whatsapp/{$seller->id}")->assertNotFound();
        $this->postJson("/conectar-whatsapp/{$seller->id}/concluir", ['code' => 'META-CODE'])->assertNotFound();
        $this->postJson("/conectar-whatsapp/{$seller->id}/sessao", ['payload' => []])->assertNotFound();

        $this->actingAs($admin)
            ->postJson("/organization/team/{$seller->id}/whatsapp-link")
            ->assertNotFound();

        Http::assertNothingSent();
    }

    // ------------------------------------------------- the team screen

    /**
     * The member panel says where the member's WhatsApp stands — on
     * Coexistence, on the direct connection, not yet — and hands out nothing: connecting
     * is the member's own act, from their home.
     */
    public function test_the_member_panel_says_where_the_whatsapp_stands(): void
    {
        $seller = $this->seller();
        $admin = User::factory()->admin()->create(['organization_id' => $seller->organization_id]);

        // The words as a person reads them: whitespace folded across lines.
        $panel = fn () => preg_replace('/\s+/u', ' ', $this->actingAs($admin)->getJson(route('organization.members.edit', $seller))->assertOk()->json('content'));

        $this->assertStringContainsString('ainda não conectou o WhatsApp', $panel());
        $this->assertStringContainsString('Visão geral', $panel());
        $this->assertStringNotContainsString('signature=', $panel());
        $this->assertStringNotContainsString('Copiar link', $panel());

        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => self::HANDSET, 'status' => 'connected']);
        $this->assertStringContainsString('está conectado ao AKOP Pro como aparelho', $panel());
        $this->assertStringNotContainsString('ainda não conectou', $panel());

        $device->end('seller');
        $seller->forceFill(['whatsapp_number' => null, 'whatsapp_verified_at' => null])->save();
        $this->assertStringContainsString('ainda não cadastrou o telefone', $panel());
    }

    /**
     * A live device is not necessarily one being read. The panel says what the
     * number list says — connected, pairing, paused by the fleet stop, or
     * stopped — never "conectado" for a device AKOP Pro is not reading.
     */
    public function test_the_member_panel_reads_the_device_s_status(): void
    {
        $seller = $this->seller();
        $admin = User::factory()->admin()->create(['organization_id' => $seller->organization_id]);
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => self::HANDSET, 'status' => 'pairing']);

        $panel = fn () => preg_replace('/\s+/u', ' ', $this->actingAs($admin)->getJson(route('organization.members.edit', $seller))->assertOk()->json('content'));

        $this->assertStringContainsString('está sendo conectado ao AKOP Pro como aparelho', $panel());
        $this->assertStringNotContainsString('está conectado ao AKOP Pro como aparelho', $panel());

        $device->forceFill(['status' => 'degraded', 'stop_reason' => WhatsappLinkedDevice::FLEET_STOP])->save();
        $this->assertStringContainsString('a leitura está pausada pelo AKOP Pro', $panel());

        $device->forceFill(['stop_reason' => 'breaker_open'])->save();
        $this->assertStringContainsString('o AKOP Pro parou de ler as conversas dele', $panel());
        $this->assertStringNotContainsString('está conectado ao AKOP Pro como aparelho', $panel());

        $device->forceFill(['status' => 'reconnecting', 'stop_reason' => null])->save();
        $this->assertStringContainsString('está conectado ao AKOP Pro como aparelho', $panel());
    }

    /**
     * A form nested in another is dropped by the browser's parser, and a
     * `data-ak-ajax` button naming it dies in `new FormData(null)` without a
     * word. Parsed with the HTML5 parser, which drops it exactly as the browser
     * does — a `str_contains` would read it as present.
     */
    public function test_every_button_on_the_member_panel_finds_its_form(): void
    {
        $seller = $this->seller();
        $admin = User::factory()->admin()->create(['organization_id' => $seller->organization_id]);

        $html = $this->actingAs($admin)
            ->getJson(route('organization.members.edit', $seller))
            ->assertOk()
            ->json('content');

        $document = HTMLDocument::createFromString('<!doctype html><body>'.$html, LIBXML_NOERROR);

        $targets = array_map(
            fn ($button) => $button->getAttribute('data-ak-ajax'),
            iterator_to_array($document->querySelectorAll('[data-ak-ajax]')),
        );

        $this->assertNotEmpty($targets);

        foreach ($targets as $id) {
            $this->assertSame('form', $document->getElementById($id)?->localName, "data-ak-ajax=\"{$id}\" names no form");
        }

        foreach (['name', 'email', 'role'] as $field) {
            $this->assertNotNull($document->querySelector("#member-form [name=\"{$field}\"]"), "{$field} left the member form");
        }
    }

    // ------------------------------------------------------------------ helpers

    private function seller(bool $decided = true): User
    {
        $organization = Organization::factory()->create();
        Tenancy::use($organization);

        if ($decided) {
            $organization->update([
                'import_whatsapp_history' => false,
                'import_whatsapp_history_decided_at' => now(),
            ]);
        }

        return User::factory()->create([
            'organization_id' => $organization->id,
            'role' => UserRole::Salesperson->value,
            // The fake WABA's first number: the line renewed has to be the
            // seller's own login handset.
            'whatsapp_number' => self::HANDSET,
            'whatsapp_verified_at' => now(),
        ]);
    }

    /** A salesperson holding the fake WABA's first line, connected before. */
    private function sellerWithALine(bool $decided = true): User
    {
        $seller = $this->seller($decided);
        $this->alreadyConnected($seller);

        WhatsappNumber::create([
            'whatsapp_account_id' => WhatsappAccount::firstWhere('waba_id', self::WABA)->id,
            'user_id' => $seller->id,
            'phone_number_id' => '2222',
            'display_phone_number' => '+55 20 98888-0001',
        ]);

        return $seller;
    }
}
