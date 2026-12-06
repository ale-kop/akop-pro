<?php

namespace Tests\Feature;

use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The second factor, run inbound: the screen shows a code and the person sends
 * it from their own handset.
 *
 * What is tested hardest is the two properties the direction buys.
 *
 * **Nothing is ever sent.** That is what makes the factor free permanently
 * rather than free until 2026-10-01, when Meta starts charging for free-form
 * messages inside the 24h window — so a test asserts that no outbound job is
 * queued anywhere on this path, and it would go red the day somebody adds a
 * friendly "você entrou!" reply.
 *
 * **The code alone is not enough.** It has to arrive from the handset already
 * paired to the account, which is what stops somebody who can read the code off
 * a screen from finishing the login from their own phone.
 *
 * The guard tests use `forgetGuards()` between changing state and asserting,
 * because the auth guard memoizes the user it resolved and the test client
 * keeps one container across requests — without it a revoked state keeps
 * answering 200.
 */
class WhatsappTwoFactorTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const HANDSET = '5520988880001';

    private const PASSWORD = 'senha-secreta-123';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', 'AKOP-PRO-WABA');
        config()->set('services.whatsapp.assistant.number', '5520999990000');

        Queue::fake();
    }

    // ------------------------------------------------------------- the branch

    public function test_a_correct_password_alone_does_not_sign_anybody_in(): void
    {
        $user = $this->protectedUser();

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('redirect', route('login.whatsapp.create'));

        // The whole point: the password checked out and there is still no
        // session.
        $this->assertGuest();
    }

    public function test_a_wrong_password_never_reaches_the_challenge(): void
    {
        $user = $this->protectedUser();

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'errada',
        ])->assertStatus(422);

        Tenancy::useId($user->organization_id);

        // No challenge is opened either — otherwise guessing passwords would be
        // a way to make somebody's phone light up.
        $this->assertNull($user->fresh()->whatsapp_login_code);
    }

    public function test_somebody_without_the_factor_signs_in_as_before(): void
    {
        $user = $this->protectedUser(twoFactor: false);

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('redirect', route('profile.show', $user));

        $this->assertAuthenticatedAs($user);
    }

    public function test_the_password_returns_to_the_page_that_asked_for_it(): void
    {
        $user = $this->protectedUser(twoFactor: false);
        $wanted = route('calendar.index', ['semana' => '2026-11-09']);

        $this->get($wanted)->assertRedirect(route('login.create'));

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('redirect', $wanted);
    }

    /**
     * The password step hands over to the handset without granting anything,
     * so it must leave the requested page for the step that does.
     */
    public function test_the_requested_page_survives_the_handset_step(): void
    {
        $user = $this->protectedUser();
        $wanted = route('calendar.index', ['semana' => '2026-11-09']);

        $this->get($wanted)->assertRedirect(route('login.create'));

        $code = $this->startLogin($user);
        $this->reply('LOGIN '.$code);

        $this->getJson(route('login.whatsapp.status'))
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('redirect', $wanted);
    }

    /**
     * A factor that outlived the handset able to answer it would be a lockout
     * with no way out but support.
     */
    public function test_unpairing_falls_back_to_the_password_rather_than_locking_the_account(): void
    {
        $user = $this->protectedUser();

        Tenancy::useId($user->organization_id);
        $user->forceFill(['whatsapp_number' => null, 'whatsapp_verified_at' => null])->save();

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        $this->assertAuthenticatedAs($user->fresh());
    }

    // ------------------------------------------------------ answering it

    public function test_the_handset_answers_and_the_browser_is_let_in(): void
    {
        $user = $this->protectedUser();

        $code = $this->startLogin($user);

        $this->get(route('login.whatsapp.create'))->assertOk()->assertSee($code);

        // Still waiting: nothing has arrived yet.
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'waiting');
        $this->assertGuest();

        $this->reply('LOGIN '.$code);

        $this->getJson(route('login.whatsapp.status'))
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('redirect', route('profile.show', $user));

        $this->assertAuthenticatedAs($user->fresh());
    }

    /**
     * The property that makes this a factor rather than a formality.
     */
    public function test_a_code_sent_from_another_handset_does_nothing(): void
    {
        $user = $this->protectedUser();
        $code = $this->startLogin($user);

        $this->reply('LOGIN '.$code, from: '5520900000009');

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'waiting');
        $this->assertGuest();
    }

    public function test_a_wrong_code_from_the_right_handset_does_nothing(): void
    {
        $user = $this->protectedUser();
        $this->startLogin($user);

        $this->reply('LOGIN ZZZZZZ');

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'waiting');
        $this->assertGuest();
    }

    public function test_an_expired_challenge_sends_the_person_back_to_the_start(): void
    {
        $user = $this->protectedUser();
        $code = $this->startLogin($user);

        $this->reply('LOGIN '.$code);

        Tenancy::useId($user->organization_id);
        $user->forceFill(['whatsapp_login_expires_at' => now()->subMinute()])->save();

        // Confirmed, but too late — the confirmation does not outlive the
        // window it was issued for.
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'waiting');
        $this->assertGuest();
    }

    /**
     * One confirmation, one session. A tab that kept polling must not be able
     * to spend the same answer twice.
     */
    public function test_a_confirmation_cannot_be_replayed(): void
    {
        $user = $this->protectedUser();
        $code = $this->startLogin($user);

        $this->reply('LOGIN '.$code);
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'ready');

        Tenancy::useId($user->organization_id);
        $fresh = $user->fresh();

        $this->assertNull($fresh->whatsapp_login_code);
        $this->assertNull($fresh->whatsapp_login_confirmed_at);
    }

    public function test_the_challenge_page_is_unreachable_without_a_pending_login(): void
    {
        $this->get(route('login.whatsapp.create'))->assertRedirect(route('login.create'));

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'expired');
    }

    // ------------------------------------------------------------- the cost

    /**
     * The claim the whole design rests on, asserted rather than described.
     *
     * If a reply is ever added to this path it becomes a billed Service Message
     * per login from 2026-10-01, and this goes red.
     */
    public function test_confirming_sends_no_whatsapp_message_at_all(): void
    {
        $user = $this->protectedUser();
        $code = $this->startLogin($user);

        Queue::fake();

        $this->reply('LOGIN '.$code);
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'ready');

        Queue::assertNothingPushed();
    }

    /**
     * A login code must never be handed to the classifier: that is a paid AI
     * call, a wrong answer, and a second factor that silently does not work.
     */
    public function test_a_login_code_is_never_classified_as_an_assistant_command(): void
    {
        $user = $this->protectedUser();
        $code = $this->startLogin($user);

        Queue::fake();

        $this->reply('LOGIN '.$code);

        Queue::assertNotPushed(HandleAssistantCommand::class);
    }

    // -------------------------------------------------------- turning it on

    public function test_the_factor_cannot_be_armed_without_a_paired_handset(): void
    {
        $user = $this->protectedUser(twoFactor: false, paired: false);

        $this->actingAs($user)
            ->patchJson(route('profile.whatsapp.two-factor.update', $user), [
                'whatsapp_two_factor' => true,
            ])->assertStatus(422);

        Tenancy::useId($user->organization_id);

        // Arming a factor nothing can answer is the one failure this feature
        // must not have.
        $this->assertFalse($user->fresh()->whatsapp_two_factor);
    }

    public function test_a_paired_salesperson_turns_it_on_from_the_profile(): void
    {
        $user = $this->protectedUser(twoFactor: false);

        $this->actingAs($user)
            ->patchJson(route('profile.whatsapp.two-factor.update', $user), [
                'whatsapp_two_factor' => true,
            ])->assertOk();

        Tenancy::useId($user->organization_id);
        $this->assertTrue($user->fresh()->whatsapp_two_factor);
    }

    // ------------------------------------------------------------------ helpers

    private function protectedUser(bool $twoFactor = true, bool $paired = true): User
    {
        $organization = Organization::factory()->create();
        Tenancy::use($organization);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'password' => Hash::make(self::PASSWORD),
        ]);

        $user->forceFill([
            'whatsapp_number' => $paired ? self::HANDSET : null,
            'whatsapp_verified_at' => $paired ? now() : null,
            'whatsapp_two_factor' => $twoFactor,
        ])->save();

        Tenancy::forget();

        return $user;
    }

    /**
     * Posts the credentials and returns the code now on screen.
     */
    private function startLogin(User $user): string
    {
        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        Tenancy::useId($user->organization_id);

        $code = $user->fresh()->whatsapp_login_code;

        Tenancy::forget();

        // The guard memoized whatever it resolved during the POST; without this
        // the assertions below would read a stale answer.
        $this->app['auth']->forgetGuards();

        return $code;
    }

    /**
     * One inbound message, through the real webhook job.
     */
    private function reply(string $text, string $from = self::HANDSET): void
    {
        (new ProcessWhatsAppWebhook([
            'entry' => [[
                'id' => 'AKOP-PRO-WABA',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => 'ASSISTANT-NUMBER-ID'],
                        'messages' => [[
                            'id' => 'wamid.'.uniqid(),
                            'from' => $from,
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ]))->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        Tenancy::forget();
        $this->app['auth']->forgetGuards();
    }
}
