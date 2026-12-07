<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\View\Components\Profile\WhatsappChannel;
use App\View\Components\Profile\WhatsappSetup;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\AssertsWhatsAppLinks;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The handset's endpoints — issuing a pairing code, polling for it, the notices,
 * disconnecting — and the "Meu WhatsApp" card in the account modal, which is
 * what is left to adjust once the handset is registered. The pairing itself
 * completes on Meta's webhook and is covered by `AssistantPairingTest`; the
 * setup card on the home, where registering and connecting happen, by
 * `WhatsappSetupTest`.
 */
class WhatsappChannelScreenTest extends TestCase
{
    use AssertsWhatsAppLinks, RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.number', '5520999999999');
    }

    public function test_it_issues_a_pairing_code_and_returns_the_card(): void
    {
        $user = $this->seller();

        $response = $this->actingAs($user)
            ->postJson(route('profile.whatsapp.pairing.store', $user), ['current_password' => 'password']);

        // The home's setup card is where the code is asked for and shown.
        $response->assertOk()
            ->assertJsonPath('updatableSlots.0.id', WhatsappSetup::SLOT_ID);

        $fresh = $user->fresh();

        $this->assertNotNull($fresh->whatsapp_pairing_code);
        $this->assertTrue($fresh->whatsapp_pairing_expires_at->isFuture());

        // The card has to show the exact message to send, and the wa.me link
        // that sends it — the code alone is not actionable.
        $content = $response->json('updatableSlots.0.content');

        $this->assertStringContainsString(
            PairSellerNumber::KEYWORD.' '.$fresh->whatsapp_pairing_code,
            $content,
        );
        $this->assertStringContainsString('https://wa.me/5520999999999', $content);

        // This card polls for the pairing; leaving it loses the moment it turns.
        $this->assertWhatsAppLinksOpenElsewhere($content);

        // `poll-slot.js` only arms itself on pending/processing. Without this
        // the tab would sit on a code that never turns into a connection.
        $this->assertStringContainsString('data-status="pending"', $content);
    }

    /**
     * A wa.me link to nowhere is worse than an honest empty state, and this is
     * our own configuration missing — nothing the salesperson can act on.
     */
    public function test_it_refuses_to_issue_a_code_with_no_assistant_number_configured(): void
    {
        config()->set('services.whatsapp.assistant.number', null);

        $user = $this->seller();

        $this->actingAs($user)
            ->postJson(route('profile.whatsapp.pairing.store', $user), ['current_password' => 'password'])
            ->assertNotFound();

        $this->assertNull($user->fresh()->whatsapp_pairing_code);
    }

    /**
     * The whole screen is self-only, like the password and the sales profile
     * beside it.
     */
    public function test_it_refuses_to_touch_someone_elses_channel(): void
    {
        $user = $this->seller();
        $colleague = User::factory()->create(['organization_id' => $user->organization_id]);

        $this->actingAs($user)
            ->postJson(route('profile.whatsapp.pairing.store', $colleague))
            ->assertForbidden();

        $this->actingAs($user)
            ->getJson(route('profile.whatsapp.show', $colleague))
            ->assertForbidden();

        $this->actingAs($user)
            ->patchJson(route('profile.whatsapp.notices.update', $colleague), ['whatsapp_notices' => 1])
            ->assertForbidden();

        $this->actingAs($user)
            ->deleteJson(route('profile.whatsapp.destroy', $colleague))
            ->assertForbidden();
    }

    /**
     * The poll endpoint is what turns "code outstanding" into "connected" in a
     * tab nobody touched — the pairing happened on another device entirely.
     */
    public function test_the_poll_endpoint_reports_the_connection_once_it_lands(): void
    {
        $user = $this->seller();

        $code = app(PairSellerNumber::class)->issue($user);

        $this->assertStringContainsString(
            'data-status="pending"',
            $this->actingAs($user)
                ->getJson(route('profile.whatsapp.show', $user))
                ->json('updatableSlots.0.content'),
        );

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '5520988880001');

        $content = $this->actingAs($user->fresh())
            ->getJson(route('profile.whatsapp.show', $user))
            ->json('updatableSlots.0.content');

        // Polling has to stop, or the tab keeps hitting the endpoint forever.
        $this->assertStringContainsString('data-status="idle"', $content);
        $this->assertStringContainsString('+55 20 98888-0001', $content);
    }

    /**
     * Being reachable and wanting to be reached are two different facts:
     * turning notices off must not cost the pairing, or opting back in would
     * mean pairing the handset again.
     */
    public function test_turning_notices_off_keeps_the_number_paired(): void
    {
        $user = $this->pairedSeller();

        $this->actingAs($user)
            ->patchJson(route('profile.whatsapp.notices.update', $user), [])
            ->assertOk()
            ->assertJsonPath('updatableSlots.0.id', WhatsappChannel::SLOT_ID);

        $fresh = $user->fresh();

        $this->assertFalse($fresh->whatsapp_notices);
        $this->assertSame('5520988880001', $fresh->whatsapp_number);
        $this->assertNotNull($fresh->whatsapp_verified_at);
        $this->assertTrue($fresh->hasVerifiedWhatsapp());
        $this->assertFalse($fresh->wantsWhatsappNotices());
    }

    public function test_turning_notices_back_on_does_not_require_pairing_again(): void
    {
        $user = $this->pairedSeller();

        $this->actingAs($user)
            ->patchJson(route('profile.whatsapp.notices.update', $user), [])
            ->assertOk();

        $this->actingAs($user->fresh())
            ->patchJson(route('profile.whatsapp.notices.update', $user), ['whatsapp_notices' => 1])
            ->assertOk();

        $this->assertTrue($user->fresh()->wantsWhatsappNotices());
    }

    public function test_disconnecting_clears_the_channel(): void
    {
        $user = $this->pairedSeller();

        $this->actingAs($user)
            ->deleteJson(route('profile.whatsapp.destroy', $user), ['current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('updatableSlots.0.id', WhatsappChannel::SLOT_ID);

        $this->assertNull($user->fresh()->whatsapp_number);

        Tenancy::forget();
        $this->assertNull(User::forWhatsappNumber('5520988880001'));
    }

    /**
     * The mail goes out after the change, which must stand whether or not it
     * could be queued.
     */
    public function test_a_failed_mail_does_not_fail_the_disconnection(): void
    {
        Exceptions::fake();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('mail is down'));

        $user = $this->pairedSeller();

        $this->actingAs($user)
            ->deleteJson(route('profile.whatsapp.destroy', $user), ['current_password' => 'password'])
            ->assertOk();

        $this->assertNull($user->fresh()->whatsapp_number);
        Exceptions::assertReported(RuntimeException::class);
    }

    /**
     * With no password and no confirmed address, the paired handset is the only
     * way into the account: unpairing it would leave a login nobody can finish.
     */
    public function test_an_account_with_no_other_way_in_cannot_disconnect_its_handset(): void
    {
        $user = $this->pairedSeller();
        $user->forceFill(['password' => null, 'email_verified_at' => null])->save();

        $this->actingAs($user->fresh())
            ->deleteJson(route('profile.whatsapp.destroy', $user))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'única forma de entrar'));

        $this->assertSame('5520988880001', $user->fresh()->whatsapp_number);

        $html = collect($this->actingAs($user->fresh())
            ->getJson(route('profile.whatsapp.show', $user))
            ->assertOk()
            ->json('updatableSlots'))->firstWhere('id', WhatsappChannel::SLOT_ID)['content'];

        // The destroy and poll routes share a URL, so the form is what says it is offered.
        $this->assertStringNotContainsString('whatsapp-unpair-form', $html);
        $this->assertStringContainsString('única forma de entrar', $html);
    }

    public function test_a_confirmed_address_alone_is_a_way_back_in(): void
    {
        $user = $this->pairedSeller();
        $user->forceFill(['password' => null, 'email_verified_at' => now()])->save();

        $this->actingAs($user->fresh())
            ->deleteJson(route('profile.whatsapp.destroy', $user))
            ->assertOk();

        $this->assertNull($user->fresh()->whatsapp_number);
    }

    public function test_a_password_alone_is_a_way_back_in(): void
    {
        $user = $this->pairedSeller();
        $user->forceFill(['email_verified_at' => null])->save();
        $this->assertTrue($user->fresh()->hasPassword());

        $this->actingAs($user->fresh())
            ->deleteJson(route('profile.whatsapp.destroy', $user), ['current_password' => 'password'])
            ->assertOk();
    }

    /**
     * Disconnecting changes the home behind the modal too: its setup card
     * reopens step 1. Without the second slot the page would go on showing a
     * confirmed telephone until it was reloaded.
     */
    public function test_disconnecting_also_reopens_the_setup_card(): void
    {
        $user = $this->pairedSeller();

        $slots = $this->actingAs($user)
            ->deleteJson(route('profile.whatsapp.destroy', $user), ['current_password' => 'password'])
            ->assertOk()
            ->json('updatableSlots');

        $setup = collect($slots)->firstWhere('id', WhatsappSetup::SLOT_ID);

        $this->assertNotNull($setup);
        $this->assertCardSays('Cadastre e confirme seu telefone', $setup['content']);
    }

    // ------------------------------------------------- the modal's own card

    /**
     * Registering the handset left the modal for the home, so an unpaired
     * modal points there — and offers nothing that issues a code itself.
     */
    public function test_the_modal_sends_an_unpaired_person_to_the_home(): void
    {
        $user = $this->seller();

        $card = $this->cardFor($user);

        $this->assertCardSays('Cadastre e confirme seu telefone na Visão geral', $card);
        $this->assertStringContainsString(route('profile.show', $user), $card);
        $this->assertStringNotContainsString(route('profile.whatsapp.pairing.store', $user), $card);
        $this->assertStringNotContainsString('data-ak-poll-slot', $card);
    }

    /**
     * Even with a code outstanding: the code is shown, and polled for, on the
     * home. Two cards polling the same pairing would be two timers for one
     * message.
     */
    public function test_the_modal_does_not_poll_for_a_pending_code(): void
    {
        $user = $this->sellerAwaitingACode();

        $card = $this->cardFor($user);

        $this->assertStringNotContainsString('data-ak-poll-slot', $card);
        $this->assertStringNotContainsString(PairSellerNumber::KEYWORD.' ', $card);
    }

    /**
     * Paired with no business line: the assistant answers, and not one
     * customer conversation is arriving. The card says which half is missing
     * and where it is connected, rather than reporting "conectado".
     */
    public function test_the_modal_says_the_business_line_is_missing_and_where_to_connect_it(): void
    {
        $user = $this->pairedSeller();
        $this->decide();

        $card = $this->cardFor($user);

        $this->assertCardSays('Suas conversas com clientes ainda não entram no AKOP Pro', $card);
        $this->assertStringContainsString(route('profile.show', $user), $card);
        $this->assertStringNotContainsString('data-ak-wa-signup', $card);
        $this->assertStringNotContainsString('conectar-whatsapp', $card);
    }

    /**
     * With the line in, the settings are what is left: notices and the
     * hardened mode.
     */
    public function test_the_modal_holds_the_settings_once_paired(): void
    {
        $user = $this->sellerWithANumber();
        $code = app(PairSellerNumber::class)->issue($user);
        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '5520988880001');
        Tenancy::useId($user->organization_id);

        $card = $this->cardFor($user);

        $this->assertCardSays('Suas conversas com clientes entram no AKOP Pro por este número', $card);
        $this->assertStringContainsString('whatsapp-notices-form', $card);
        $this->assertStringContainsString('whatsapp-two-factor-form', $card);
    }

    /**
     * Records the organization's LGPD answer, which is the gate on offering the
     * business connection at all.
     */
    private function decide(): void
    {
        Tenancy::current()->update([
            'import_whatsapp_history' => false,
            'import_whatsapp_history_decided_at' => now(),
        ]);
    }

    /**
     * Renders the card the way a request does.
     *
     * `fresh()` is not tidiness: `Model::shouldBeStrict()` is on outside
     * production and `UserFactory` never sets the `whatsapp_*` columns, so a
     * model straight out of `create()` does not *have* those attributes and
     * reading one throws `MissingAttributeException`. In production the
     * component always receives a model loaded from the database.
     */
    private function cardFor(User $user): string
    {
        $user = $user->fresh();

        $this->actingAs($user);

        return (new WhatsappChannel($user))->toSlot()['content'];
    }

    /**
     * A sentence the card renders, matched through the line breaks the Blade
     * puts in the middle of it.
     *
     * Copy long enough to be worth asserting is copy long enough to be wrapped,
     * and HTML whitespace is not content — matching the raw string would mean
     * every reflow of a paragraph breaking a test about what it says.
     */
    private function assertCardSays(string $sentence, string $card): void
    {
        $this->assertStringContainsString($sentence, $this->flatten($card));
    }

    private function assertCardDoesNotSay(string $sentence, string $card): void
    {
        $this->assertStringNotContainsString($sentence, $this->flatten($card));
    }

    private function flatten(string $html): string
    {
        return preg_replace('/\s+/u', ' ', $html);
    }

    private function seller(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(
            ['organization_id' => Organization::factory()->create()],
            $attributes,
        ));

        Tenancy::useId($user->organization_id);

        return $user;
    }

    /**
     * A salesperson holding a line in the organization's WABA but with no
     * pairing — the state an administrator produces by assigning a number on
     * the team screen, and the only one where turning the notices on is still a
     * step of its own.
     */
    private function sellerWithANumber(): User
    {
        $user = $this->seller();

        $account = WhatsappAccount::create([
            'user_id' => $user->id,
            'waba_id' => 'WABA-1',
            'access_token' => 'token-do-cliente',
            'token_expires_at' => null,
        ]);

        WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => 'PHONE-1',
            'display_phone_number' => '+55 20 99999-9999',
            'verified_name' => 'Loja',
            'last_event_at' => now(),
        ]);

        return $user->fresh();
    }

    /**
     * A salesperson who asked for the notices and has not sent the message yet
     * — the state the card renders as the pending banner.
     */
    private function sellerAwaitingACode(): User
    {
        $user = $this->seller();

        app(PairSellerNumber::class)->issue($user);

        return $user->fresh();
    }

    private function pairedSeller(): User
    {
        $user = $this->seller();

        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '5520988880001');
        Tenancy::useId($user->organization_id);

        return $user->fresh();
    }
}
