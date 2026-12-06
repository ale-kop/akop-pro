<?php

namespace Tests\Feature;

use App\Actions\Onboarding\AdvanceWhatsappOnboarding;
use App\Actions\Organizations\IssueJoinLink;
use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Enums\OnboardingStep;
use App\Enums\UserRole;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Jobs\SendOnboardingReply;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Models\WhatsappOnboarding;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Signing up by messaging AKOP Pro's own WhatsApp number.
 *
 * Two invariants carry the feature, and both are the kind that pass by accident
 * if not tested for directly:
 *
 * - **The whole conversation runs with no tenant.** There is no organization
 *   until the last message — that is the entire premise — so every read and
 *   write before it has to work with `app.organization_id` empty. A test that
 *   left a tenant set from a factory would pass while production returned null.
 * - **The account is created with no password.** WhatsApp proves a handset, not
 *   an inbox, and a password is only ever chosen through a signed link. A
 *   sign-up that quietly became another way would look like a feature and be a
 *   hole.
 */
class WhatsappOnboardingTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const ASSISTANT_WABA = 'AKOP-PRO-WABA';

    private const HANDSET = '5520988880001';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', self::ASSISTANT_WABA);
        config()->set('services.whatsapp.assistant.number', '5520999990000');
        config()->set('akop.onboarding.cold_reply', true);

        Queue::fake();
        Mail::fake();
    }

    // ------------------------------------------------------------------ script

    /**
     * The script is one question. One message after ENTRAR the account exists,
     * the handset is bound, and the reply says how to sign in and offers the
     * connection. Put a step back into the script and this fails.
     */
    public function test_a_sign_up_completes_on_the_name(): void
    {
        $this->send(AdvanceWhatsappOnboarding::KEYWORD);
        $this->assertReplyContains('Isto cria uma organização nova');
        $this->assertReplyContains('preciso do seu nome');

        $this->send('Ana Souza');

        $onboarding = WhatsappOnboarding::firstWhere('whatsapp_number', self::HANDSET);

        $this->assertSame(OnboardingStep::Completed, $onboarding->step);
        $this->assertNotNull($onboarding->completed_at);

        // The account, read with no tenant — `users` is outside RLS, which is
        // the only reason any of this is reachable here.
        $user = User::withoutGlobalScope('organization')->findOrFail($onboarding->user_id);

        $this->assertSame('Ana Souza', $user->name);

        // Whoever starts a company is its administrator, in an organization
        // named after them until they rename it.
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertSame('Ana Souza', Tenancy::runFor(
            $user->organization_id,
            fn () => Organization::find($user->organization_id)?->name,
        ));

        // The handset is bound and verified: the assistant answers here from
        // now on, and "Entrar com WhatsApp" signs this person in on the web.
        $this->assertSame(self::HANDSET, $user->whatsapp_number);
        $this->assertNotNull($user->whatsapp_verified_at);

        // One tap into the site, the help word, and the next step.
        $this->assertReplyContains('/login/link/');
        $this->assertReplyContains('*AJUDA*');
        $this->assertReplyContains('Próximo passo: conectar a sua conta ao seu WhatsApp');
    }

    /**
     * The link in the welcome is the real thing: the button behind it signs
     * this account in, and nobody else's.
     */
    public function test_the_welcome_link_signs_the_new_account_in(): void
    {
        $this->completeSignup();

        preg_match('~https?://\S+/login/link/(\S+)~', $this->lastReply(), $match);
        $this->assertNotEmpty($match, 'No sign-in link in the welcome.');

        $user = User::withoutGlobalScope('organization')->firstWhere('whatsapp_number', self::HANDSET);

        $this->get($match[0])->assertOk();
        $this->assertGuest();

        $this->postJson(route('login.link.store', ['token' => $match[1]]))
            ->assertJsonPath('redirect', route('profile.show', $user));

        $this->assertAuthenticatedAs($user);
    }

    /**
     * A handset and a name. No password — WhatsApp proves a handset, not an
     * inbox, and a password is still only ever chosen through a signed link —
     * and no address, which is optional contact data added from the profile.
     */
    public function test_the_account_it_creates_has_no_password_and_no_address(): void
    {
        $this->completeSignup();

        $user = User::withoutGlobalScope('organization')->firstWhere('whatsapp_number', self::HANDSET);

        $this->assertNull($user->password);
        $this->assertNull($user->email);
        Mail::assertNothingQueued();
    }

    /**
     * The welcome only names the next step. Where to connect, and the history
     * decision before it, are the site's to show — a connect link in a sign-up
     * message was more than a simple onboarding should carry.
     */
    public function test_a_founder_is_only_told_the_next_step(): void
    {
        $this->completeSignup();

        $this->assertReplyContains('Próximo passo: conectar a sua conta ao seu WhatsApp');
        $this->assertStringNotContainsString('/conectar-whatsapp/', $this->lastReply());
        $this->assertStringNotContainsString('ligado ao assistente', $this->lastReply());
    }

    /**
     * The script has no e-mail and no business-number question left, and a row
     * is either waiting for a name or done.
     */
    public function test_the_script_has_only_the_name_to_ask(): void
    {
        $this->assertSame(
            [OnboardingStep::AwaitingName, OnboardingStep::Completed],
            OnboardingStep::cases(),
        );
    }

    // ------------------------------------------------------- guarding the number

    /**
     * The whole conversation must survive `app.organization_id` being empty,
     * because in production it always is.
     */
    public function test_the_conversation_runs_with_no_tenant(): void
    {
        Tenancy::forget();

        $this->completeSignup();

        $this->assertSame(1, WhatsappOnboarding::where('step', OnboardingStep::Completed->value)->count());
    }

    /**
     * Meta redelivers what it does not get a 200 for. With one question left,
     * a redelivered name arrives after the account exists — and must create
     * nothing twice and say nothing twice.
     */
    public function test_a_name_redelivered_after_completion_creates_nothing_twice(): void
    {
        $this->send(AdvanceWhatsappOnboarding::KEYWORD);
        $this->send('Ana Souza', messageId: 'wamid.REPEAT');

        $this->assertSame(1, User::withoutGlobalScope('organization')->where('whatsapp_number', self::HANDSET)->count());

        Queue::fake();

        $this->send('Ana Souza', messageId: 'wamid.REPEAT');

        // One account — and with it one organization, since a founder's is
        // created in the same transaction (`organizations` is under RLS and
        // cannot be counted from here).
        Queue::assertNotPushed(SendOnboardingReply::class);
        $this->assertSame(1, User::withoutGlobalScope('organization')->count());
    }

    /**
     * The ceiling on re-prompting. Without it every unusable answer buys an
     * outbound message, which is the amplifier the silence rule exists to
     * prevent, only slower.
     */
    public function test_it_stops_re_prompting_after_three_unusable_answers(): void
    {
        $this->send(AdvanceWhatsappOnboarding::KEYWORD);

        // None of these has a letter in it — not a name by the script's own
        // (deliberately loose) test.
        $this->send('1');
        $this->send('?');
        $this->send('...');

        $this->assertStringContainsString('Vou parar por aqui', $this->lastReply());

        Queue::fake();
        $this->send('e agora');

        // Silence, not another hint: a hint here would reinstate one outbound
        // message per inbound one at a slower rate.
        Queue::assertNotPushed(SendOnboardingReply::class);
        $this->assertSame(0, User::withoutGlobalScope('organization')->count());
    }

    /**
     * The migration that shrank the script deletes conversations still
     * mid-script rather than translating them — they hold a name at most — and
     * never touches a finished one.
     */
    public function test_the_migration_deletes_only_unfinished_conversations(): void
    {
        $finished = WhatsappOnboarding::create([
            'whatsapp_number' => '5520900000001',
            'step' => OnboardingStep::Completed->value,
            'completed_at' => now(),
        ]);
        WhatsappOnboarding::create([
            'whatsapp_number' => '5520900000002',
            'step' => OnboardingStep::AwaitingName->value,
        ]);

        (require database_path('migrations/2026_10_23_075139_delete_unfinished_whatsapp_onboardings.php'))->up();

        $this->assertSame([$finished->id], WhatsappOnboarding::pluck('id')->all());
    }

    // ------------------------------------------------------------ the join link

    public function test_a_join_code_puts_the_person_on_an_existing_team(): void
    {
        [$organization, $invite] = $this->organizationWithLink();

        $this->send(AdvanceWhatsappOnboarding::KEYWORD.' '.$invite->code);
        $this->assertReplyContains('convidado para a equipe');
        $this->assertReplyContains('preciso do seu nome');

        $this->send('Bruno Lima');

        $user = User::withoutGlobalScope('organization')->firstWhere('whatsapp_number', self::HANDSET);

        $this->assertSame($organization->id, $user->organization_id);

        // A link can never confer authority — promotion stays an explicit act
        // on the team screen.
        $this->assertSame(UserRole::Salesperson, $user->role);
        $this->assertNull($user->password);
        $this->assertNull($user->email);
        Mail::assertNothingQueued();

        Tenancy::useId($organization->id);
        $this->assertSame(1, $invite->fresh()->join_count);
    }

    /**
     * Not even when the organization has already decided about the history,
     * which used to put the loginless connect link in this message.
     */
    public function test_a_joiner_is_only_told_the_next_step(): void
    {
        [$organization, $invite] = $this->organizationWithLink();

        Tenancy::runFor($organization->id, fn () => $organization->update([
            'import_whatsapp_history' => false,
            'import_whatsapp_history_decided_at' => now(),
        ]));

        $this->send(AdvanceWhatsappOnboarding::KEYWORD.' '.$invite->code);
        $this->send('Bruno Lima');

        $this->assertReplyContains('Você entrou na equipe da *'.$organization->name.'*');
        $this->assertReplyContains('/login/link/');
        $this->assertReplyContains('Próximo passo: conectar a sua conta ao seu WhatsApp');
        $this->assertStringNotContainsString('/conectar-whatsapp/', $this->lastReply());
    }

    public function test_a_revoked_code_starts_nothing(): void
    {
        [$organization, $invite] = $this->organizationWithLink();

        Tenancy::useId($organization->id);
        app(IssueJoinLink::class)->revoke($invite);
        Tenancy::forget();

        $this->send(AdvanceWhatsappOnboarding::KEYWORD.' '.$invite->code);

        $this->assertStringContainsString('não está mais válido', $this->lastReply());

        // Deliberately not started as a new organization: the person meant to
        // join a specific team, and silently founding a company of their own
        // instead is a surprising thing to discover later.
        $this->assertSame(0, WhatsappOnboarding::whereNotNull('organization_invite_id')->count());
    }

    /**
     * A link rotated while somebody was mid-conversation has to stop working at
     * the moment it is used, not at the moment it was tapped.
     */
    public function test_a_code_revoked_mid_conversation_does_not_let_anybody_in(): void
    {
        [$organization, $invite] = $this->organizationWithLink();

        $this->send(AdvanceWhatsappOnboarding::KEYWORD.' '.$invite->code);

        Tenancy::useId($organization->id);
        app(IssueJoinLink::class)->revoke($invite);
        Tenancy::forget();

        $this->send('Bruno Lima');

        $this->assertStringContainsString('foi trocado enquanto conversávamos', $this->lastReply());
        $this->assertNull(User::withoutGlobalScope('organization')->firstWhere('whatsapp_number', self::HANDSET));
    }

    // ----------------------------------------------------------- the cold reply

    public function test_an_unknown_number_gets_one_hint_a_day_and_then_silence(): void
    {
        $this->send('oi, o que é isso aqui?');

        $this->assertStringContainsString(AdvanceWhatsappOnboarding::KEYWORD, $this->lastReply());

        Queue::fake();
        $this->send('alguém aí?');

        // One handset, one hint a day — which is what makes a single number
        // useless as an amplifier however often it writes.
        Queue::assertNotPushed(SendOnboardingReply::class);
    }

    public function test_the_hint_can_be_switched_off_entirely(): void
    {
        config()->set('akop.onboarding.cold_reply', false);

        Queue::fake();
        $this->send('oi');

        // The escape hatch for the day the quality rating moves: back to the
        // silence an unrecognized number used to get.
        Queue::assertNotPushed(SendOnboardingReply::class);
    }

    public function test_the_global_cap_stops_a_flood_of_new_handsets(): void
    {
        config()->set('akop.onboarding.cold_reply_daily_cap', 2);

        $this->send('oi', from: '5520900000001');
        $this->send('oi', from: '5520900000002');

        Queue::fake();
        $this->send('oi', from: '5520900000003');

        // Not a capacity limit but a tripwire: a day past the cap is a day
        // somebody is doing this on purpose.
        Queue::assertNotPushed(SendOnboardingReply::class);
    }

    /**
     * The rule this whole feature bends, still standing where it was not bent.
     */
    public function test_a_paired_salesperson_is_never_treated_as_a_sign_up(): void
    {
        $seller = $this->pairedSeller();

        Queue::fake();
        $this->send('quem está parado?', from: $seller->whatsapp_number);

        Queue::assertNotPushed(SendOnboardingReply::class);
        $this->assertSame(0, WhatsappOnboarding::count());
    }

    // ------------------------------------------------------------------ helpers

    private function completeSignup(): void
    {
        $this->send(AdvanceWhatsappOnboarding::KEYWORD);
        $this->send('Ana Souza');
    }

    /**
     * @return array{0: Organization, 1: OrganizationInvite}
     */
    private function organizationWithLink(): array
    {
        $organization = Organization::factory()->create();
        Tenancy::use($organization);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => UserRole::Admin->value,
        ]);

        $this->actingAs($admin);
        $invite = app(IssueJoinLink::class)->handle();

        Tenancy::forget();
        app('auth')->forgetGuards();

        return [$organization, $invite];
    }

    private function pairedSeller(): User
    {
        $organization = Organization::factory()->create();
        Tenancy::use($organization);

        $seller = User::factory()->create([
            'organization_id' => $organization->id,
            'whatsapp_number' => '5520911112222',
            'whatsapp_verified_at' => now(),
        ]);

        Tenancy::forget();

        return $seller;
    }

    /**
     * One inbound message, all the way through the real webhook job.
     *
     * Driven from `ProcessWhatsAppWebhook` rather than by calling the action,
     * so the routing that decides sign-up-versus-assistant is inside what is
     * being tested.
     */
    private function send(string $text, string $from = self::HANDSET, ?string $messageId = null): void
    {
        (new ProcessWhatsAppWebhook([
            'entry' => [[
                'id' => self::ASSISTANT_WABA,
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => 'ASSISTANT-NUMBER-ID'],
                        'messages' => [[
                            'id' => $messageId ?? 'wamid.'.uniqid(),
                            'from' => $from,
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ]))->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));
    }

    private function lastReply(): string
    {
        $pushed = collect(Queue::pushed(SendOnboardingReply::class));

        $this->assertTrue($pushed->isNotEmpty(), 'No onboarding reply was queued.');

        return $pushed->last()->text;
    }

    private function assertReplyContains(string $needle): void
    {
        $this->assertStringContainsString($needle, $this->lastReply());
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('onboarding-hint:'.self::HANDSET);

        parent::tearDown();
    }
}
