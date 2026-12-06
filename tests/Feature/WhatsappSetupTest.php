<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\LinkedDevice\FleetState;
use App\Support\Tenancy;
use App\View\Components\Profile\WhatsappSetup;
use App\View\Components\Profile\WhatsappSetupEntry;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsWhatsAppLinks;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Configure seu WhatsApp" — the setup flow in #focus-modal, screen by screen,
 * and the card on the home that opens it.
 *
 * The flow is a slot and every screen is decided by the server, so what these
 * tests guard is that each fact on record — a handset, a code outstanding, a
 * line and its health, whether the direct connection takes pairings, who is reading — opens
 * the screen it should and nothing else. A new number connects through AKOP
 * ZAP whatever the WhatsApp (owner, 2026-11-28); Meta's popup is left for
 * renewing a line already connected through Coexistence.
 */
class WhatsappSetupTest extends TestCase
{
    use AssertsWhatsAppLinks, RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.number', '5520999999999');
        config()->set('services.whatsapp.signup_config_id', 'SIGNUP-CONFIG');
        config()->set('akop.direct.enabled', true);
    }

    // ------------------------------------------------------ step 1, the handset

    public function test_with_no_handset_the_flow_opens_on_the_phone(): void
    {
        $user = $this->member();
        $card = $this->cardFor($user);

        $this->assertCardSays('Cadastre e confirme seu telefone', $card);
        $this->assertCardSays('Cadastrar meu telefone', $card);
        $this->assertSame('phone', $this->screenOf($card));

        // The business line has to be the handset, so before there is one the
        // connection is not offered at all.
        $this->assertStringNotContainsString('data-ak-wa-signup', $card);

        $entry = $this->entryFor($user);
        $this->assertCardSays('0 de 2', $entry);
        $this->assertCardSays('Começar', $entry);
    }

    /**
     * The step's old name was "Conectar meu WhatsApp ao AKOP Pro" — which is
     * what step 2 is called now, and one name for two steps was half of why
     * they read as unrelated.
     */
    public function test_registering_the_handset_is_not_called_connecting(): void
    {
        $this->assertCardDoesNotSay('Conectar meu WhatsApp ao AKOP Pro', $this->cardFor($this->member()));
    }

    public function test_a_pending_code_is_shown_and_polled_for(): void
    {
        $user = $this->member();
        app(PairSellerNumber::class)->issue($user);

        $card = $this->cardFor($user);

        $this->assertStringContainsString(PairSellerNumber::KEYWORD.' '.$user->fresh()->whatsapp_pairing_code, $card);
        $this->assertStringContainsString('https://wa.me/5520999999999', $card);
        $this->assertWhatsAppLinksOpenElsewhere($card);

        // `poll-slot.js` arms itself only on pending; the pairing lands on the
        // webhook, and this tab has no other way to find out.
        $this->assertStringContainsString('data-status="pending"', $card);
        $this->assertStringContainsString(route('profile.whatsapp.show', $user), $card);
    }

    /**
     * On a computer the handset is the other device in the room, so the link
     * comes as a QR Code to point it at; on a phone it is a button. Both are
     * in the HTML and the pointer picks — the width would pick wrong for a
     * narrow window on a laptop that still has a camera to aim.
     */
    public function test_a_pending_code_leads_with_a_qr_code_on_a_computer_and_a_button_on_a_phone(): void
    {
        $user = $this->member();
        app(PairSellerNumber::class)->issue($user);

        $document = $this->document($this->cardFor($user));

        $desktop = $document->querySelector('.pointer-coarse\:hidden');
        $this->assertNotNull($desktop);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $desktop->innerHTML);
        $this->assertCardSays('Aponte a câmera do celular', $desktop->innerHTML);
        $this->assertCardSays('Abrir o WhatsApp neste computador', $desktop->innerHTML);

        $phone = $document->querySelector('.pointer-coarse\:flex');
        $this->assertNotNull($phone);
        $this->assertStringNotContainsString('<img', $phone->innerHTML);
        $this->assertCardSays('Abrir o WhatsApp', $phone->innerHTML);
    }

    /**
     * The QR Code is the wa.me link itself, drawn here — the pairing code in
     * it must not go to an outside service to be rendered.
     */
    public function test_the_code_s_qr_code_is_drawn_locally(): void
    {
        $user = $this->member();
        app(PairSellerNumber::class)->issue($user);

        $card = $this->cardFor($user);

        $this->assertMatchesRegularExpression('/<img src="data:image\/svg\+xml;base64,[^"]+" alt="QR Code que abre/', $card);
        $this->assertStringNotContainsString('api.qrserver', $card);
        $this->assertStringNotContainsString('chart.googleapis', $card);
    }

    /**
     * An administrator can assign a line to somebody who never paired. Step 2
     * is then done while step 1 is not — the order is read off each fact.
     */
    public function test_a_line_assigned_before_the_pairing_leaves_step_one_open_and_step_two_done(): void
    {
        $user = $this->member();
        $this->lineFor($user);

        $card = $this->cardFor($user);

        $this->assertCardSays('Cadastrar meu telefone', $card);
        $this->assertSame(['Telefone' => 'current', 'Conexão' => 'done'], $this->stepsOf($card));
        $this->assertCardSays('1 de 2', $this->entryFor($user));
    }

    // ------------------------------------------------- step 2, the direct connection

    /**
     * Every role, decided or not, meets the same screen: the direct-connection offer and
     * nothing of Meta's. No radios, no Facebook, no wait for an administrator —
     * the wait was Coexistence's, and Coexistence is not how a number connects
     * any more.
     */
    #[DataProvider('everyone')]
    public function test_a_new_number_connects_through_akop_zap(UserRole $role, bool $decided): void
    {
        $user = $this->paired($role);
        if ($decided) {
            $this->decide();
        }

        $card = $this->cardFor($user);

        $this->assertSame('connect', $this->screenOf($card));
        $this->assertSame(['Telefone' => 'done', 'Conexão' => 'current'], $this->stepsOf($card));
        $this->assertStringContainsString(route('profile.linked-device.store', $user), $card);
        $this->assertCardSays('Do mesmo jeito para o WhatsApp e para o WhatsApp Business', $card);

        $this->assertStringNotContainsString('data-ak-wa-signup', $card);
        $this->assertStringNotContainsString('whatsapp_method', $card);
        $this->assertStringNotContainsString('data-ak-wa-history-choices', $card);
        $this->assertStringNotContainsString('conectar-whatsapp', $card);
        $this->assertCardDoesNotSay('Facebook', $card);
        $this->assertCardDoesNotSay('Esperando o administrador', $card);
    }

    public static function everyone(): array
    {
        return [
            'salesperson, undecided' => [UserRole::Salesperson, false],
            'manager, undecided' => [UserRole::Manager, false],
            'admin, undecided' => [UserRole::Admin, false],
            'salesperson, decided' => [UserRole::Salesperson, true],
            'admin, decided' => [UserRole::Admin, true],
        ];
    }

    /**
     * The direct connection is the only way in, so a channel switched off is nobody new
     * connecting: the flow says so and offers nothing the server would refuse.
     * The home says it too, with no button into a flow that has nothing to do.
     */
    public function test_with_the_channel_off_nothing_new_connects(): void
    {
        config()->set('akop.direct.enabled', false);

        $user = $this->paired(UserRole::Admin);
        $card = $this->cardFor($user);

        $this->assertSame('unavailable', $this->screenOf($card));
        $this->assertCardSays('A conexão do WhatsApp está pausada', $card);
        $this->assertStringNotContainsString(route('profile.linked-device.store', $user), $card);
        $this->assertStringNotContainsString('data-ak-wa-signup', $card);

        $entry = $this->entryFor($user);
        $this->assertCardSays('A conexão do WhatsApp está pausada', $entry);
        $this->assertStringNotContainsString(route('profile.whatsapp.setup', $user), $entry);
    }

    /** A fleet stop the drain saw closes the door the same way. */
    public function test_a_fleet_stop_closes_the_connection_too(): void
    {
        Mail::fake();
        app(FleetState::class)->record(['stopped' => ['stopped' => true, 'reason' => 'forbidden']]);

        $user = $this->paired(UserRole::Salesperson);

        $this->assertSame('unavailable', $this->screenOf($this->cardFor($user)));

        app(FleetState::class)->record(['stopped' => ['stopped' => false, 'reason' => null]]);

        $this->assertSame('connect', $this->screenOf($this->cardFor($user)));
    }

    // -------------------------------------- renewing a Coexistence line

    /**
     * The holder of a line renews it through the same session-backed endpoint
     * an administrator does (`WhatsappAccountPolicy::renew`) — there is no
     * signed door any more.
     */
    public function test_a_salesperson_renews_through_their_own_session(): void
    {
        $seller = $this->paired(UserRole::Salesperson);
        $this->decide();
        $this->expire($this->lineFor($seller));

        $card = $this->cardFor($seller);

        $this->assertStringContainsString('data-ak-wa-signup-start', $card);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*data-ak-wa-signup-start[^>]*\sdisabled\b/', $card);
        $this->assertStringContainsString('signup\/finish', $card);
        $this->assertStringNotContainsString('conectar-whatsapp', $card);
        $this->assertStringNotContainsString('signature=', $card);
    }

    /** The popup cannot be told which number to accept, so the screen names it. */
    public function test_the_renewal_names_the_number_it_can_connect(): void
    {
        $user = $this->paired(UserRole::Salesperson);
        $this->decide();
        $this->expire($this->lineFor($user));

        $this->assertCardSays('Reconecte o número +55 20 98888-0001', $this->cardFor($user));
    }

    /**
     * A line from before the history decision existed still asks it on the
     * renewal — Meta's import window governs it — of whoever may decide, and
     * shows everybody else the wait.
     */
    public function test_an_undecided_renewal_asks_the_administrator_and_shows_the_wait_to_others(): void
    {
        $admin = $this->paired(UserRole::Admin);
        $this->expire($this->lineFor($admin));
        $card = $this->cardFor($admin);

        $this->assertStringContainsString('data-ak-wa-history-choices', $card);
        $this->assertMatchesRegularExpression('/<button[^>]*data-ak-wa-signup-start[^>]*\sdisabled\b/', $card);
        $this->assertSame('current', $this->stepsOf($card)['Histórico']);

        $seller = $this->paired(UserRole::Salesperson);
        $this->expire($this->lineFor($seller));
        $card = $this->cardFor($seller);

        $this->assertCardSays('Espera a decisão do administrador sobre o histórico.', $card);
        $this->assertStringNotContainsString('data-ak-wa-history-choices', $card);
        $this->assertSame('attention', $this->stepsOf($card)['Histórico']);
    }

    /**
     * Saving the answer from the renewal brings the screen back with
     * Reconectar enabled — the server, not the JS, says it is possible.
     */
    public function test_answering_it_unlocks_reconectar(): void
    {
        $admin = $this->paired(UserRole::Admin, name: 'Ana Admin');
        $this->expire($this->lineFor($admin));

        $slots = $this->actingAs($admin)
            ->patchJson(route('organization.history-import.update'), ['import_whatsapp_history' => false])
            ->assertOk()
            ->json('updatableSlots');

        $card = collect($slots)->firstWhere('id', WhatsappSetup::SLOT_ID)['content'];

        $this->assertCardSays('Histórico: não importar.', $card);
        $this->assertCardSays('Decidido por Ana Admin', $card);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*data-ak-wa-signup-start[^>]*\sdisabled\b/', $card);
    }

    /**
     * While Meta's popup is open the flow says so, from CSS alone: the markup
     * for it ships with the screen and `whatsapp-signup.js` only marks the root.
     */
    public function test_the_renewal_carries_its_meta_window_open_state(): void
    {
        $user = $this->paired(UserRole::Admin);
        $this->decide();
        $this->expire($this->lineFor($user));

        $card = $this->cardFor($user);

        $this->assertStringContainsString('group/signup', $card);
        $this->assertStringContainsString('group-data-[signup-open=true]/signup:flex', $card);
        $this->assertCardSays('Termine na janela da Meta', $card);
        $this->assertCardSays('A janela não abriu?', $card);
    }

    /**
     * Our configuration missing is not the person's to fix: no button, a
     * sentence saying who to tell.
     */
    public function test_with_no_signup_configuration_there_is_no_button(): void
    {
        config()->set('services.whatsapp.signup_config_id', null);

        $admin = $this->paired(UserRole::Admin);
        $this->decide();
        $this->expire($this->lineFor($admin));

        $card = $this->cardFor($admin);

        $this->assertStringNotContainsString('data-ak-wa-signup-start', $card);
        $this->assertCardSays('Avise o suporte do AKOP Pro', $card);
    }

    // --------------------------------------------------- done, and broken

    public function test_with_both_steps_done_the_card_is_one_line_of_status(): void
    {
        $user = $this->paired(UserRole::Salesperson);
        $this->lineFor($user);

        $entry = $this->entryFor($user);

        $this->assertCardSays('Seu WhatsApp está no AKOP Pro', $entry);
        $this->assertCardDoesNotSay('Configure seu WhatsApp', $entry);
        $this->assertStringNotContainsString('data-ak-wa-signup', $entry);
        $this->assertStringContainsString(route('profile.edit', $user), $entry);
        $this->assertStringNotContainsString(route('profile.whatsapp.setup', $user), $entry);

        // The flow, if it was open when the line landed, ends on its own word.
        $card = $this->cardFor($user);
        $this->assertSame('done', $this->screenOf($card));
        $this->assertCardSays('Ir para o painel', $card);
    }

    /**
     * An expired token or a line gone quiet reopens step 2 as a reconnection —
     * the same number, which is what the alerts tell people to do.
     */
    public function test_an_expired_connection_reopens_step_two_as_a_reconnection(): void
    {
        $user = $this->paired(UserRole::Admin);
        $this->decide();
        $this->lineFor($user)->account->forceFill(['token_expires_at' => now()->subDay()])->save();

        $card = $this->cardFor($user);

        $this->assertCardSays('A conexão com o AKOP Pro expirou', $card);
        $this->assertCardSays('Reconectar', $card);
        $this->assertStringContainsString('data-ak-wa-signup-start', $card);

        $entry = $this->entryFor($user);
        $this->assertCardSays('A conexão com o AKOP Pro expirou', $entry);
        $this->assertCardSays('Resolver', $entry);
    }

    public function test_a_silent_line_reopens_step_two_too(): void
    {
        $user = $this->paired(UserRole::Admin);
        $this->decide();
        $this->lineFor($user)->forceFill(['last_event_at' => now()->subDays(30)])->save();

        $card = $this->cardFor($user);

        $this->assertCardSays('Seu WhatsApp está sem sinal', $card);
        $this->assertCardSays('Reconectar', $card);
    }

    // ------------------------------------------------------------ the home

    /**
     * The home carries where the setup stands and the door to it — never the
     * flow, which opens in #focus-modal, away from everything else on the page.
     */
    public function test_the_home_carries_the_card_and_not_the_flow(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('id="'.WhatsappSetupEntry::SLOT_ID.'"', false)
            ->assertSee('Cadastre e confirme seu telefone')
            ->assertSee('id="focus-modal"', false)
            ->assertSee('data-ak-modal-open="focus-modal"', false)
            ->assertSee(route('profile.whatsapp.setup', $user), false)
            ->assertDontSee('id="'.WhatsappSetup::SLOT_ID.'"', false)
            ->assertDontSee('data-ak-wa-signup', false);
    }

    /**
     * `whatsapp-signup.js` reads the first `data-ak-wa-signup` in the document.
     * A copy on the home would win over the modal's — so the card carries none
     * in any state, the ones that open the connection included.
     */
    public function test_the_card_never_carries_the_signup_configuration(): void
    {
        $admin = $this->paired(UserRole::Admin);
        $this->decide();
        $this->expire($this->lineFor($admin));

        $this->assertStringContainsString('data-ak-wa-signup', $this->cardFor($admin));
        $this->assertStringNotContainsString('data-ak-wa-signup', $this->entryFor($admin));
    }

    public function test_the_flow_opens_in_the_modal(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->getJson(route('profile.whatsapp.setup', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, 'id="'.WhatsappSetup::SLOT_ID.'"')
                && str_contains($html, 'Cadastre e confirme seu telefone'));
    }

    public function test_the_flow_is_only_for_its_owner(): void
    {
        $user = $this->member();
        $colleague = User::factory()->create(['organization_id' => $user->organization_id]);

        $this->actingAs($colleague)
            ->getJson(route('profile.whatsapp.setup', $user))
            ->assertForbidden();
    }

    // ------------------------------------------------- opening by itself

    /**
     * The first visit to the home opens the flow by itself, and says so on the
     * account: a reload, another tab or another device must not open it again.
     */
    public function test_the_first_visit_opens_the_flow_by_itself_once(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('data-ak-modal-autoopen', false);

        $this->assertNotNull($user->fresh()->whatsapp_setup_offered_at);

        $this->actingAs($user->fresh())
            ->get(route('profile.show', $user))
            ->assertOk()
            ->assertDontSee('data-ak-modal-autoopen', false);
    }

    /**
     * A setup already finished has nothing to open — the first visit is still
     * spent, so a line that drops later does not throw the modal at anybody.
     */
    public function test_a_finished_setup_does_not_open_by_itself(): void
    {
        $user = $this->paired(UserRole::Salesperson);
        $this->lineFor($user);

        $this->actingAs($user)
            ->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Seu WhatsApp está no AKOP Pro')
            ->assertDontSee('data-ak-modal-autoopen', false);

        $this->assertNotNull($user->fresh()->whatsapp_setup_offered_at);
    }

    /**
     * The expired-connection e-mail links the line's owner to their own home
     * with `?abrir=whatsapp`, which opens the flow holding "Reconectar" even
     * though the first visit was spent long ago. Without the parameter the
     * spent visit still holds.
     */
    public function test_the_reconnect_link_opens_the_flow_again(): void
    {
        $user = $this->paired(UserRole::Admin);
        $this->decide();
        $this->lineFor($user)->account->forceFill(['token_expires_at' => now()->subDay()])->save();
        $user->forceFill(['whatsapp_setup_offered_at' => now()->subMonth()])->save();

        $this->actingAs($user)
            ->get(route('profile.show', ['user' => $user, 'abrir' => 'whatsapp']))
            ->assertOk()
            ->assertSee('data-ak-modal-autoopen', false);

        $this->actingAs($user)
            ->get(route('profile.show', $user))
            ->assertOk()
            ->assertDontSee('data-ak-modal-autoopen', false);
    }

    /**
     * The card the poll and every write re-render is built by `slot()`, which
     * never carries the instruction — or each re-render would reopen the modal
     * over the step somebody is on.
     */
    public function test_a_re_rendered_card_never_opens_the_flow(): void
    {
        $user = $this->member();

        $this->assertNull($user->fresh()->whatsapp_setup_offered_at);
        $this->assertStringNotContainsString('data-ak-modal-autoopen', $this->entryFor($user));
    }

    /**
     * Nothing here can be finished without AKOP Pro's own number, and that is
     * our configuration, not something the person can act on.
     */
    public function test_with_no_assistant_number_the_card_is_empty(): void
    {
        config()->set('services.whatsapp.assistant.number', null);

        $user = $this->member();

        $this->actingAs($user)
            ->get(route('profile.show', $user))
            ->assertOk()
            ->assertDontSee('Configure seu WhatsApp')
            ->assertDontSee('Cadastre e confirme seu telefone');
    }

    /**
     * The banner this card replaced shipped pointing a salesperson at the App
     * Review evidence console, which answers them 404. Nothing on the card may
     * send anybody there.
     */
    public function test_the_card_never_points_at_the_evidence_screen(): void
    {
        foreach ([UserRole::Salesperson, UserRole::Manager, UserRole::Admin] as $role) {
            $this->assertStringNotContainsString(route('whatsapp.demo.index'), $this->cardFor($this->member($role)));
        }
    }

    // ------------------------------------------------------------- motion

    /**
     * `step-progress.js` animates the keys that were not on screen before, and
     * the poll re-renders the card every three seconds. A key that changed on
     * its own — a timestamp, a random id — would replay its motion on every
     * tick, so the same state has to name its parts the same way twice.
     */
    public function test_the_same_state_names_its_parts_the_same_way_twice(): void
    {
        $user = $this->member();
        app(PairSellerNumber::class)->issue($user);

        $first = $this->stepKeys($this->cardFor($user));
        $this->travel(5)->seconds();
        $second = $this->stepKeys($this->cardFor($user));

        $this->assertNotEmpty($first);
        $this->assertSame($first, $second);
    }

    /**
     * What a change of state puts on screen is what moves: the screen that
     * opened, and nothing of the one before it.
     */
    public function test_finishing_step_one_brings_the_next_screen_to_animate(): void
    {
        $user = $this->member(UserRole::Admin);
        $before = $this->stepKeys($this->cardFor($user));

        $after = $this->stepKeys($this->cardFor($this->pair($user)));

        $this->assertSame(['screen:connect'], array_values(array_diff($after, $before)));
    }

    public function test_deciding_the_history_brings_the_decision_and_the_button(): void
    {
        $admin = $this->paired(UserRole::Admin);
        $this->expire($this->lineFor($admin));
        $before = $this->stepKeys($this->cardFor($admin));

        $this->decide();
        $after = $this->stepKeys($this->cardFor($admin));

        $this->assertEqualsCanonicalizing(
            ['history:0', 'connect:ready'],
            array_values(array_diff($after, $before)),
        );
    }

    public function test_finishing_everything_brings_the_tick(): void
    {
        $user = $this->paired(UserRole::Salesperson);
        $this->lineFor($user);

        $keys = $this->stepKeys($this->cardFor($user));

        $this->assertContains('screen:done', $keys);
        $this->assertContains('done:tick', $keys);
    }

    /**
     * A key with no motion on its element animates nothing — the module marks
     * it and no CSS answers. Each one carries its `data-[entered=true]`
     * animation, across the states that render them.
     */
    public function test_every_named_part_has_a_motion_to_play(): void
    {
        $admin = $this->paired(UserRole::Admin);
        $this->decide();
        $states = [$this->cardFor($admin)];

        $line = $this->lineFor($admin);
        $states[] = $this->cardFor($admin);

        $this->expire($line);
        $states[] = $this->cardFor($admin);

        $seller = $this->member();
        app(PairSellerNumber::class)->issue($seller);
        $states[] = $this->cardFor($seller);

        $checked = 0;

        foreach ($states as $card) {
            foreach ($this->document($card)->querySelectorAll('[data-ak-step-key]') as $part) {
                $this->assertStringContainsString(
                    'motion-safe:data-[entered=true]:animate-step-',
                    (string) $part->getAttribute('class'),
                    $part->getAttribute('data-ak-step-key').' has no motion.',
                );
                $checked++;
            }
        }

        $this->assertGreaterThan(5, $checked);
    }

    /**
     * Remembered per person: two accounts in one browser session must not
     * read each other's "before".
     */
    public function test_the_card_is_remembered_per_person(): void
    {
        $user = $this->member();

        $this->assertStringContainsString('data-ak-step-progress="whatsapp-setup:'.$user->id.'"', $this->cardFor($user));
    }

    // ------------------------------------------------------------- helpers

    /**
     * @return list<string>
     */
    private function stepKeys(string $card): array
    {
        $keys = [];

        foreach ($this->document($card)->querySelectorAll('[data-ak-step-key]') as $part) {
            $keys[] = $part->getAttribute('data-ak-step-key');
        }

        return $keys;
    }

    private function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString('<!doctype html><body>'.$html, LIBXML_NOERROR);
    }

    /**
     * Pairs a member who already exists — the change of state, not a fresh
     * paired account.
     */
    private function pair(User $user): User
    {
        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '5520988880001');
        Tenancy::useId($user->organization_id);

        return $user->fresh();
    }

    /**
     * Renders the card the way a request does — `fresh()` for the reason
     * `WhatsappChannelScreenTest::cardFor()` gives.
     */
    private function cardFor(User $user): string
    {
        $user = $user->fresh();

        $this->actingAs($user);

        return WhatsappSetup::slot($user)['content'];
    }

    private function entryFor(User $user): string
    {
        $user = $user->fresh();

        $this->actingAs($user);

        return WhatsappSetupEntry::slot($user)['content'];
    }

    /** Which screen the flow drew, read off the key `step-progress.js` animates. */
    private function screenOf(string $card): ?string
    {
        foreach ($this->stepKeys($card) as $key) {
            if (str_starts_with($key, 'screen:')) {
                return substr($key, strlen('screen:'));
            }
        }

        return null;
    }

    /**
     * The bar across the top of the flow, as label => state.
     *
     * @return array<string, string>
     */
    private function stepsOf(string $card): array
    {
        $steps = [];

        foreach ($this->document($card)->querySelectorAll('ol[aria-label="Etapas"] > li:not([aria-hidden])') as $step) {
            $label = trim(preg_replace('/\s+/u', ' ', $step->textContent));
            $label = trim(preg_replace('/^\d\s*/', '', $label));
            $class = (string) $step->getAttribute('class');

            $steps[$label] = match (true) {
                str_contains($class, 'text-good-ink') => 'done',
                str_contains($class, 'text-hot-ink') => 'attention',
                str_contains($class, 'text-ink') => 'current',
                default => 'todo',
            };
        }

        return $steps;
    }

    private function member(UserRole $role = UserRole::Salesperson, string $name = 'Bruno'): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'role' => $role->value,
            'name' => $name,
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function paired(UserRole $role, string $name = 'Bruno'): User
    {
        return $this->pair($this->member($role, $name));
    }

    private function decide(): void
    {
        Tenancy::current()->update([
            'import_whatsapp_history' => false,
            'import_whatsapp_history_decided_at' => now(),
        ]);
    }

    private function expire(WhatsappNumber $line): void
    {
        $line->account->forceFill(['token_expires_at' => now()->subDay()])->save();
    }

    private function lineFor(User $user): WhatsappNumber
    {
        $account = WhatsappAccount::create([
            'user_id' => $user->id,
            'waba_id' => 'WABA-'.$user->id,
            'access_token' => 'token-do-cliente',
            'token_expires_at' => null,
        ]);

        return WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => 'PHONE-'.$user->id,
            'display_phone_number' => '+55 20 98888-0001',
            'verified_name' => 'Loja',
            'last_event_at' => now(),
        ]);
    }

    private function assertCardSays(string $sentence, string $card): void
    {
        $this->assertStringContainsString($sentence, $this->flatten($card));
    }

    private function assertCardDoesNotSay(string $sentence, string $card): void
    {
        $this->assertStringNotContainsString($sentence, $this->flatten($card));
    }

    /**
     * The text a person reads: tags out, whitespace folded. A sentence with a
     * number set in bold is still one sentence.
     */
    private function flatten(string $html): string
    {
        return preg_replace('/\s+/u', ' ', strip_tags($html));
    }
}
