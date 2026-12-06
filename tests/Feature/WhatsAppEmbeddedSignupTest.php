<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesWhatsAppGraph;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

class WhatsAppEmbeddedSignupTest extends TestCase
{
    use FakesWhatsAppGraph;
    use RefreshesTenantDatabase;

    public function test_it_connects_the_waba_authorized_by_the_client(): void
    {
        $this->fakeGraph();

        $user = $this->admin();
        $this->alreadyConnected($user);

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk()
            ->assertJson(['type' => 'success', 'reload' => 1]);

        $account = WhatsappAccount::withoutGlobalScopes()->firstWhere('waba_id', self::WABA);

        $this->assertSame($user->organization_id, $account->organization_id);
        $this->assertNotNull($account->subscribed_at);

        // All of the WABA's numbers, not just the first: that is what allows
        // one number per salesperson.
        $numbers = WhatsappNumber::withoutGlobalScopes()->orderBy('id')->get();

        $this->assertSame(['2222', '3333'], $numbers->pluck('phone_number_id')->all());
        $this->assertSame('+55 20 98888-0001', $numbers->first()->display_phone_number);
        $this->assertTrue($numbers->every(fn (WhatsappNumber $number) => $number->whatsapp_account_id === $account->id));
        $this->assertTrue($numbers->every(fn (WhatsappNumber $number) => $number->organization_id === $account->organization_id));

        // The connector owns the line that is their handset, and only that one:
        // a line's owner reads every message on it, and the second number is
        // somebody else's phone. It waits for its holder to pair.
        $this->assertSame($user->id, $numbers->firstWhere('phone_number_id', '2222')->user_id);
        $this->assertNull($numbers->firstWhere('phone_number_id', '3333')->user_id);
    }

    /**
     * A WABA can carry several people's lines. Each goes to the member whose
     * login handset it is — the same answer pairing gives — and never to
     * whoever happened to connect it.
     */
    public function test_each_number_goes_to_the_member_whose_handset_it_is(): void
    {
        $this->fakeGraph();

        $admin = $this->admin();
        $this->alreadyConnected($admin);
        $seller = User::factory()->create([
            'organization_id' => $admin->organization_id,
            'whatsapp_number' => '5520988880002',
            'whatsapp_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk();

        $this->assertSame($admin->id, WhatsappNumber::firstWhere('phone_number_id', '2222')->user_id);
        $this->assertSame($seller->id, WhatsappNumber::firstWhere('phone_number_id', '3333')->user_id);
    }

    /**
     * Reconnecting renews a token (expired, or a new number on the WABA); it
     * says nothing about who holds which phone, so a line that has an owner
     * keeps it.
     */
    public function test_it_keeps_the_seller_assigned_to_a_number_on_reconnect(): void
    {
        $this->fakeGraph();

        $admin = $this->admin();
        $seller = User::factory()->create(['organization_id' => $admin->organization_id]);

        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'user_id' => $admin->id,
            'waba_id' => self::WABA,
            'access_token' => 'token-antigo',
        ]);

        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $seller->id,
            'phone_number_id' => '2222',
            'display_phone_number' => 'número antigo',
        ]);

        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk();

        $number = WhatsappNumber::withoutGlobalScopes()->firstWhere('phone_number_id', '2222');

        $this->assertSame($seller->id, $number->user_id);
        // The data coming from Meta, on the other hand, does get refreshed.
        $this->assertSame('+55 20 98888-0001', $number->display_phone_number);

        // And the number that did not exist yet came in with nobody — not with
        // whoever connected, whose handset it is not.
        $this->assertNull(WhatsappNumber::withoutGlobalScopes()->firstWhere('phone_number_id', '3333')->user_id);
    }

    /**
     * A number can be migrated between businesses at Meta and arrive inside a
     * WABA we do not know yet — `phone_number_id`'s global unique matters to
     * routing just as much as the WABA's.
     */
    public function test_it_refuses_a_number_already_connected_by_another_organization(): void
    {
        $this->fakeGraph();

        $other = Organization::factory()->create();

        $foreign = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $other->id,
            'waba_id' => 'OUTRO-WABA',
            'access_token' => 'token-da-outra',
        ]);

        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $other->id,
            'whatsapp_account_id' => $foreign->id,
            'phone_number_id' => '3333',
        ]);

        $this->actingAs($this->admin())
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertStatus(409)
            ->assertJson(['type' => 'error']);

        // Nothing half-done: neither the account nor the first number. The check
        // happens inside the organization that tried to connect — under RLS there
        // is no query that sees both at once.
        $this->assertNull(WhatsappAccount::firstWhere('waba_id', self::WABA));
        $this->assertNull(WhatsappNumber::firstWhere('phone_number_id', '2222'));

        Tenancy::use($other);

        $this->assertSame(
            $other->id,
            WhatsappNumber::firstWhere('phone_number_id', '3333')->organization_id,
        );
    }

    /**
     * Webhook routing is by waba_id: if two organizations could connect the same
     * WABA, the messages would silently go to one of them.
     */
    public function test_it_refuses_a_waba_already_connected_by_another_organization(): void
    {
        $this->fakeGraph();

        $other = Organization::factory()->create();

        WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $other->id,
            'waba_id' => self::WABA,
            'access_token' => 'token-da-outra',
        ]);

        $this->actingAs($this->admin())
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertStatus(409)
            ->assertJson(['type' => 'error']);

        // Whoever tried to connect got nothing; the WABA still belongs solely to
        // the other organization.
        $this->assertSame(0, WhatsappAccount::count());

        Tenancy::use($other);

        $this->assertSame(1, WhatsappAccount::count());
        $this->assertSame(
            $other->id,
            WhatsappAccount::firstWhere('waba_id', self::WABA)->organization_id,
        );
    }

    public function test_it_reconnects_the_same_waba_within_the_same_organization(): void
    {
        $this->fakeGraph();

        $user = $this->admin();

        WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'waba_id' => self::WABA,
            'access_token' => 'token-antigo',
        ]);

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk();

        $this->assertSame(1, WhatsappAccount::withoutGlobalScopes()->count());
    }

    /**
     * Embedded Signup usually returns a system token with no expiry, but when
     * Meta returns the temporary 24h one the date has to be recorded — it is the
     * only way to warn before the account stops sending.
     */
    public function test_it_stores_the_token_expiration_returned_by_meta(): void
    {
        $expiresAt = now()->addDay()->startOfSecond();

        $this->fakeGraph(expiresAt: $expiresAt->timestamp);
        $this->alreadyConnected($admin = $this->admin());

        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk();

        $account = WhatsappAccount::withoutGlobalScopes()->firstWhere('waba_id', self::WABA);

        $this->assertTrue($expiresAt->equalTo($account->token_expires_at));
        $this->assertFalse($account->tokenExpired());
    }

    /**
     * `expires_at: 0` is how Meta says "does not expire" — it must not become
     * 1970.
     */
    public function test_it_treats_a_token_without_expiration_as_permanent(): void
    {
        $this->fakeGraph(expiresAt: 0);
        $this->alreadyConnected($admin = $this->admin());

        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta']);

        $account = WhatsappAccount::withoutGlobalScopes()->firstWhere('waba_id', self::WABA);

        $this->assertNull($account->token_expires_at);
        $this->assertFalse($account->tokenExpired());
    }

    /**
     * Someone who authorizes two portfolios must not silently end up with only
     * one connected: the other one's conversations would never come in, with no
     * signal at all.
     */
    public function test_it_connects_every_waba_authorized_in_the_same_pass(): void
    {
        $this->fakeGraph(wabaIds: [self::WABA, 'SEGUNDO-WABA']);

        $user = $this->admin();
        $this->alreadyConnected($user, [self::WABA, 'SEGUNDO-WABA']);

        $response = $this->actingAs($user)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk();

        $accounts = WhatsappAccount::withoutGlobalScopes()->orderBy('id')->get();

        $this->assertSame([self::WABA, 'SEGUNDO-WABA'], $accounts->pluck('waba_id')->all());
        $this->assertTrue($accounts->every(fn (WhatsappAccount $account) => $account->organization_id === $user->organization_id));

        // Both sets of numbers come in, each under its own account.
        $this->assertSame(4, WhatsappNumber::withoutGlobalScopes()->count());

        // And the on-screen confirmation lists everything that came in.
        $this->assertStringContainsString('98888-0003', $response->json('message'));
    }

    /**
     * Embedded Signup lets whoever authorizes a number pick a fresh personal
     * Business Portfolio instead of the company's own, with no error from Meta.
     * This is the only moment that finds out and says something.
     */
    public function test_it_warns_when_the_new_waba_is_on_a_different_business_portfolio(): void
    {
        $this->fakeGraph();

        $admin = $this->admin();
        $this->alreadyConnected($admin);

        WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'waba_id' => 'WABA-JA-CONECTADA',
            'business_id' => 'portfolio-da-empresa',
            'access_token' => 'token',
        ]);

        // fakeGraph() answers every WABA's owner_business_info with 'business-1',
        // which differs from the portfolio already on record above.
        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk()
            ->assertJson(['type' => 'warning'])
            ->assertJsonFragment(['message' => 'WhatsApp conectado: +55 20 98888-0001, +55 20 98888-0002. Este número foi conectado a partir de um portfólio da Meta diferente dos outros já conectados — confirme se isso foi intencional.']);
    }

    /**
     * Nothing half-done across WABAs: if the second one runs into a number from
     * another organization, the first is not recorded either — and neither of
     * them is subscribed to the webhook.
     */
    public function test_it_connects_no_waba_when_one_of_them_is_refused(): void
    {
        $this->fakeGraph(wabaIds: [self::WABA, 'SEGUNDO-WABA']);

        $other = Organization::factory()->create();

        $foreign = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $other->id,
            'waba_id' => 'WABA-DA-OUTRA',
            'access_token' => 'token-da-outra',
        ]);

        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $other->id,
            'whatsapp_account_id' => $foreign->id,
            'phone_number_id' => '4444',
        ]);

        $this->actingAs($this->admin())
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertStatus(409);

        $this->assertNull(WhatsappAccount::withoutGlobalScopes()->firstWhere('waba_id', self::WABA));
        $this->assertNull(WhatsappAccount::withoutGlobalScopes()->firstWhere('waba_id', 'SEGUNDO-WABA'));

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'subscribed_apps'));
    }

    // ------------------------------------------- the line is the login handset

    /**
     * The administrator's screen connects only their own number. One whose
     * handset is not in the WABA authorized connects nothing — and nothing is
     * kept: no account, no number, no subscription.
     */
    public function test_the_admin_screen_refuses_a_waba_without_the_admins_handset(): void
    {
        $this->fakeGraph();

        $this->actingAs($this->admin(handset: '5520912345678'))
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, '+55 20 91234-5678'));

        $this->assertSame(0, WhatsappAccount::withoutGlobalScopes()->count());
        $this->assertSame(0, WhatsappNumber::withoutGlobalScopes()->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'subscribed_apps'));
    }

    public function test_the_admin_screen_refuses_a_reported_number_that_is_not_the_admins(): void
    {
        $this->fakeGraph();

        $this->actingAs($this->admin())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => ['event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', 'phone_number_id' => '3333'],
            ])
            ->assertStatus(422);

        $this->assertSame(0, WhatsappAccount::withoutGlobalScopes()->count());
    }

    /**
     * Reconnecting a WABA the organization already has, with nothing reported,
     * renews its token — it connects no new line, so the administrator's own
     * handset need not be in it. A legacy WABA would otherwise be impossible to
     * reconnect.
     */
    public function test_renewing_the_token_of_a_known_waba_is_not_refused(): void
    {
        $this->fakeGraph();

        $admin = $this->admin(handset: '5520912345678');

        WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'user_id' => $admin->id,
            'waba_id' => self::WABA,
            'access_token' => 'token-antigo',
        ]);

        $this->actingAs($admin)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertOk();

        $this->assertSame('token-do-cliente', WhatsappAccount::withoutGlobalScopes()->sole()->access_token);
    }

    /**
     * Without a paired handset there is nothing the line could be checked
     * against: refused before Meta is called at all.
     */
    public function test_an_admin_with_no_handset_cannot_connect(): void
    {
        $this->fakeGraph();

        $this->actingAs($this->admin(handset: null))
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    /**
     * A new number connects through the direct connection (owner, 2026-11-28), so the setup
     * flow opens no popup for one — on or off, the channel decides whether it
     * offers the pairing or says it is paused, never Meta. The renewal of a
     * line already connected here is the one screen that still opens it
     * (`WhatsappSetupTest`, "renewing a Coexistence line").
     */
    public function test_the_setup_flow_opens_no_popup_for_a_new_number(): void
    {
        config()->set('services.whatsapp.signup_config_id', 'SIGNUP-CONFIG');
        config()->set('services.whatsapp.assistant.number', '5520999999999');

        $admin = $this->admin();

        foreach ([true, false] as $enabled) {
            config()->set('akop.direct.enabled', $enabled);

            $flow = $this->actingAs($admin->fresh())
                ->getJson(route('profile.whatsapp.setup', $admin))
                ->assertOk()
                ->json('content');

            $this->assertStringNotContainsString('data-ak-wa-signup', $flow);
        }
    }
}
