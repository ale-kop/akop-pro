<?php

namespace Tests\Feature;

use App\Actions\Auth\ChallengeWhatsappLogin;
use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Jobs\SendAccessNotice;
use App\Mail\PasswordSetupLink;
use App\Models\AssistantMessage;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\AssertsWhatsAppLinks;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Entrar com WhatsApp" — signing in from the handset alone, the default
 * way in (README, "Signing in from the handset").
 *
 * The browser opens a code that names no account; whoever answers it from a
 * verified handset is who comes in. That makes it a device-code flow, and the
 * tests hold the answers to what such a flow gives up: the sender is resolved
 * by its verified handset and nothing else, the first answer is final, an
 * account in the hardened mode is never let in this way, every sign-in is
 * announced on the handset, and `ENCERRAR` ends what it opened.
 *
 * The accounts here have **no password** unless a test says otherwise — the
 * accounts this exists for.
 */
class HandsetSignInTest extends TestCase
{
    use AssertsWhatsAppLinks, RefreshesTenantDatabase;

    private const HANDSET = '5520988880001';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', 'AKOP-PRO-WABA');
        config()->set('services.whatsapp.assistant.number', '5520999990000');

        Queue::fake();
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('whatsapp-login-answers:'.self::HANDSET);

        parent::tearDown();
    }

    // ------------------------------------------------------------ signing in

    public function test_the_handset_signs_the_browser_in(): void
    {
        $user = $this->account();
        $code = $this->open();

        $this->get(route('login.whatsapp.create'))->assertOk()->assertSee($code);
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'waiting');
        $this->assertGuest();

        $this->reply('LOGIN '.$code);

        // Long on purpose: signing in costs a trip to the phone, so the
        // browser is remembered.
        $this->getJson(route('login.whatsapp.status'))
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('redirect', route('profile.show', $user))
            ->assertCookie(Auth::guard('web')->getRecallerName());

        $this->assertAuthenticatedAs($user);
    }

    /**
     * A notice on WhatsApp links to one screen. When the session has lapsed,
     * the link goes through the login page — and signing in has to land on
     * that screen, not on the home.
     */
    public function test_signing_in_returns_to_the_page_that_asked_for_it(): void
    {
        $this->account();
        $wanted = route('calendar.index', ['semana' => '2026-11-09']);

        $this->get($wanted)->assertRedirect(route('login.create'));

        $code = $this->open();
        $this->reply('LOGIN '.$code);

        $this->getJson(route('login.whatsapp.status'))
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('redirect', $wanted);
    }

    /**
     * The sender is resolved by a verified handset and by nothing else. An
     * unknown number gets the silence it always gets, and so does a number
     * written on an account that never proved it.
     */
    public function test_only_a_verified_handset_answers(): void
    {
        $this->account(['whatsapp_verified_at' => null]);
        $code = $this->open();

        $this->reply('LOGIN '.$code);
        $this->reply('LOGIN '.$code, from: '5520912345678');

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'waiting');
        $this->assertGuest();
        Queue::assertNothingPushed();
    }

    /**
     * First answer wins. A second handset answering the same code — a
     * relayed one, a guessed one — does not move the challenge to itself.
     */
    public function test_an_answered_challenge_cannot_be_rebound(): void
    {
        $first = $this->account();
        $this->account(['whatsapp_number' => '5520912345678']);
        $code = $this->open();

        $this->reply('LOGIN '.$code);
        $this->reply('LOGIN '.$code, from: '5520912345678');

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'ready');
        $this->assertAuthenticatedAs($first);
    }

    /**
     * Without this, the button would be a way around the password for every
     * account that turned the hardened mode on.
     */
    public function test_an_account_in_the_hardened_mode_is_sent_to_the_password(): void
    {
        $this->account(['password' => 'senha-forte-123', 'whatsapp_two_factor' => true]); // gitleaks:allow (test password)
        $code = $this->open();

        $this->reply('LOGIN '.$code);

        $this->getJson(route('login.whatsapp.status'))
            ->assertJsonPath('state', 'password')
            ->assertJsonPath('redirect', route('login.create'));

        $this->assertGuest();
        Queue::assertNotPushed(SendAccessNotice::class);

        // Spent: polling again does not get a second chance at it.
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'expired');
    }

    public function test_a_sign_in_is_spent_once(): void
    {
        $this->account();
        $code = $this->open();

        $this->reply('LOGIN '.$code);
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'ready');

        $this->assertFalse(app(ChallengeWhatsappLogin::class)->isOpen($code));
    }

    /**
     * A code past its ten minutes signs nobody in, however it is answered.
     */
    public function test_an_expired_challenge_sends_the_page_back(): void
    {
        $this->account();
        $code = $this->open();

        $this->travel(ChallengeWhatsappLogin::CODE_TTL_MINUTES + 1)->minutes();

        $this->reply('LOGIN '.$code);

        $this->getJson(route('login.whatsapp.status'))
            ->assertJsonPath('state', 'expired')
            ->assertJsonPath('redirect', route('login.create'));

        $this->assertGuest();
    }

    /**
     * A removed member's handset resolves to nobody — and an answer recorded
     * just before the removal does not survive it to the poll.
     */
    public function test_an_account_removed_between_answer_and_poll_is_not_signed_in(): void
    {
        $user = $this->account();
        $code = $this->open();

        $this->reply('LOGIN '.$code);
        $user->delete();

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'expired');
        $this->assertGuest();
    }

    // ------------------------------------------------- the notice and the lever

    /**
     * The code is answered at once, in WhatsApp, where sending it left the
     * person — with a way back into the site and the word that ends it. That
     * reply is the sign-in's announcement, so the tab completing adds none.
     */
    public function test_the_code_is_answered_on_the_handset_with_a_way_back(): void
    {
        $user = $this->account();
        $code = $this->open();

        $this->reply('LOGIN '.$code);

        // Before the tab has polled at all.
        Queue::assertPushed(SendAccessNotice::class, 1);
        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->userId === $user->id
            && str_contains($job->text, url('login/link').'/')
            && str_contains($job->text, 'ENCERRAR'));

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'ready');

        Queue::assertPushed(SendAccessNotice::class, 1);
    }

    /**
     * The point of the reply: the person started in a browser they cannot get
     * back to, and the link signs in whichever one it opens in. The tab that
     * opened the challenge still completes on its own — neither door spends
     * the other.
     */
    public function test_the_link_in_the_reply_signs_in_another_browser_and_the_tab_still_completes(): void
    {
        $user = $this->account();
        $this->reply('LOGIN '.$this->open());
        $tab = session('whatsapp_login');

        // Another browser: nothing of the tab's session comes along.
        $this->flushSession();
        $token = $this->tokenFromTheReply();

        $this->get(route('login.link.show', ['token' => $token]))->assertOk();
        $this->postJson(route('login.link.store', ['token' => $token]))->assertOk();
        $this->assertAuthenticatedAs($user);

        // Back to the tab, which comes back to the foreground and polls.
        Auth::logout();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->withSession(['whatsapp_login' => $tab])
            ->getJson(route('login.whatsapp.status'))
            ->assertJsonPath('state', 'ready');

        $this->assertAuthenticatedAs($user);
    }

    /**
     * Meta redelivers what it did not get a 200 for. The second delivery of
     * the same answer loses `Cache::add` and sends nothing.
     */
    public function test_a_redelivered_code_is_answered_once(): void
    {
        $this->account();
        $code = $this->open();

        $this->reply('LOGIN '.$code);
        $this->reply('LOGIN '.$code);

        Queue::assertPushed(SendAccessNotice::class, 1);
    }

    /**
     * A wrong code and an unknown number get the silence they always got.
     */
    public function test_a_code_that_signs_nobody_in_gets_no_reply(): void
    {
        $this->account();
        $code = $this->open();

        $this->reply('LOGIN ZZZZZZ');
        $this->reply('LOGIN '.$code, '5520900000000');

        Queue::assertNotPushed(SendAccessNotice::class);
    }

    /**
     * The word the notice offers ends every session of an account that has no
     * password to change.
     */
    public function test_encerrar_ends_every_session(): void
    {
        $user = $this->account();

        $this->reply('LOGIN '.$this->open());
        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'ready');
        $this->get(route('profile.show', $user))->assertOk();

        $this->reply('ENCERRAR');

        $this->get(route('profile.show', $user))->assertRedirect(route('login.create'));

        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->text === SendAccessNotice::SESSIONS_ENDED);
    }

    /**
     * "Sair" means "stop the notices" to every salesperson today, and still
     * does: it reaches the assistant and ends nothing. Reusing it would sign
     * out people who meant to mute.
     */
    public function test_sair_still_reaches_the_assistant_and_ends_nothing(): void
    {
        $user = $this->account();

        $this->reply('sair');

        Queue::assertPushed(HandleAssistantCommand::class);

        Tenancy::useId($user->organization_id);
        $this->assertSame('sair', AssistantMessage::sole()->content);
        $this->assertNull($this->reload($user)->sessions_revoked_at);
    }

    /**
     * Anchored to the whole message, like PAREAR and LOGIN: a sentence that
     * happens to contain the word is a sentence.
     */
    public function test_encerrar_inside_a_sentence_is_a_sentence(): void
    {
        $user = $this->account();

        $this->reply('vou encerrar o dia, me lembra amanhã');

        Queue::assertPushed(HandleAssistantCommand::class);
        $this->assertNull($this->reload($user)->sessions_revoked_at);
    }

    public function test_encerrar_from_an_unknown_number_gets_silence(): void
    {
        $this->reply('ENCERRAR', from: '5520912345678');

        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------- throttles

    /**
     * A guessed live code would sign the victim's browser into the guesser's
     * account, so the limit sits on the handset doing the guessing — and past
     * it, even the right code is silence.
     */
    public function test_a_handset_guessing_codes_is_ignored_past_the_ceiling(): void
    {
        $this->account();
        $code = $this->open();

        foreach (range(1, ChallengeWhatsappLogin::ANSWERS_PER_HANDSET) as $attempt) {
            $this->reply('LOGIN ZZZZZ'.$attempt % 10);
        }

        $this->reply('LOGIN '.$code);

        $this->getJson(route('login.whatsapp.status'))->assertJsonPath('state', 'waiting');
    }

    public function test_opening_challenges_is_throttled_per_address(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->postJson(route('login.whatsapp.store'))->assertOk();
        }

        $this->postJson(route('login.whatsapp.store'))->assertTooManyRequests();
    }

    // ----------------------------------------------------------------- screens

    public function test_the_login_page_leads_with_the_handset(): void
    {
        $html = $this->get(route('login.create'))->assertOk()->getContent();

        $this->assertStringContainsString(route('login.whatsapp.store'), $html);
        // Quoted: the WhatsApp route starts with the password one's URL.
        $this->assertLessThan(
            strpos($html, '"'.route('login.store').'"'),
            strpos($html, 'Entrar com WhatsApp'),
        );
    }

    /**
     * A number with no account gets silence, so the page has to say what that
     * means — the same sentence for everybody, since it cannot tell the cases
     * apart.
     */
    public function test_the_waiting_page_says_what_silence_means(): void
    {
        $this->open();

        $page = $this->get(route('login.whatsapp.create'))
            ->assertOk()
            ->assertSee('Se nada aconteceu, esse número ainda não tem conta.')
            ->assertSee('https://wa.me/5520999990000?text=ENTRAR', false);

        // The reply link and the sign-up one: this page polls for the answer,
        // so leaving it is leaving the sign-in.
        $this->assertWhatsAppLinksOpenElsewhere($page->getContent(), atLeast: 2);
    }

    // ------------------------------------------------------ the hardened mode

    /**
     * With no password, the hardened mode would refuse the handset and leave
     * nothing else to sign in with — a lockout this must not allow.
     */
    public function test_the_hardened_mode_cannot_be_turned_on_without_a_password(): void
    {
        $user = $this->account();

        $this->actingAs($user)
            ->patchJson(route('profile.whatsapp.two-factor.update', $user), ['whatsapp_two_factor' => true])
            ->assertStatus(422);

        $this->assertFalse($this->reload($user)->whatsapp_two_factor);
    }

    /**
     * The first password is chosen the one way the invitation already allows —
     * a signed link to a verified inbox — asked for from the profile.
     */
    public function test_an_account_without_a_password_is_mailed_the_link_to_create_one(): void
    {
        Mail::fake();
        $user = $this->account();

        $this->actingAs($user)
            ->postJson(route('profile.password.link', $user))
            ->assertOk();

        Mail::assertQueued(PasswordSetupLink::class, fn (PasswordSetupLink $mail) => $mail->hasTo($user->email)
            && str_contains($mail->url, '/convite/'.$user->id));
    }

    /**
     * It sets a password without asking for the current one, so an account
     * that has one is sent to "Alterar senha", which asks — and an address
     * nobody proved receives nothing.
     */
    public function test_the_link_is_refused_with_a_password_or_without_a_confirmed_address(): void
    {
        Mail::fake();
        $withPassword = $this->account(['password' => 'senha-forte-123']); // gitleaks:allow (test password)
        $unconfirmed = $this->account(['whatsapp_number' => '5520912345678', 'email_verified_at' => null]);

        $this->actingAs($withPassword)
            ->postJson(route('profile.password.link', $withPassword))
            ->assertStatus(422);

        $this->actingAs($unconfirmed)
            ->postJson(route('profile.password.link', $unconfirmed))
            ->assertStatus(422);

        Mail::assertNothingQueued();
    }

    // ---------------------------------------------------------------- helpers

    private function account(array $attributes = []): User
    {
        $user = User::factory()->create($attributes + [
            'organization_id' => Organization::factory()->create(),
            'password' => null,
            'whatsapp_number' => self::HANDSET,
            'whatsapp_verified_at' => now(),
        ]);

        if (array_key_exists('whatsapp_two_factor', $attributes)) {
            $user->forceFill(['whatsapp_two_factor' => $attributes['whatsapp_two_factor']])->save();
        }

        return $user;
    }

    /**
     * "Entrar com WhatsApp", and the code it put on screen.
     */
    private function open(): string
    {
        $this->postJson(route('login.whatsapp.store'))->assertOk();

        return session('whatsapp_login.code');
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

    /**
     * The token of the sign-in link the reply to the code carried.
     */
    private function tokenFromTheReply(): string
    {
        $job = Queue::pushed(SendAccessNotice::class)->first();

        preg_match('#/login/link/([A-Za-z0-9]+)#', $job->text, $matches);

        return $matches[1];
    }

    private function reload(User $user): User
    {
        return User::withoutGlobalScope('organization')->findOrFail($user->id);
    }
}
