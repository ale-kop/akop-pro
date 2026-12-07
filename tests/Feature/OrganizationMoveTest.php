<?php

namespace Tests\Feature;

use App\Actions\LinkedDevice\EndLinkedDevices;
use App\Actions\Organizations\ConvertColleagueThreads;
use App\Actions\Organizations\JoinOrganization;
use App\Actions\Organizations\MoveToOrganization;
use App\Actions\Organizations\RemoveMember;
use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Enums\UsageFeature;
use App\Enums\UserRole;
use App\Exceptions\WhatsappNumberReassigned;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Jobs\SendAccessNotice;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Changing organization from the handset: a known number sends a team's
 * `ENTRAR <code>`, is told what stays behind, and answers `TROCAR`.
 *
 * One person, one organization — so this is the remedy for the commonest
 * mistake once the doors close: somebody who was invited, found the product
 * through the sign-up page instead of the link, and founded an organization of
 * their own. What is held hardest is the order (join first, remove second: two
 * accounts on failure, never zero) and the rule for leaving.
 */
class OrganizationMoveTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const HANDSET = '5520988880001';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', 'AKOP-PRO-WABA');
        config()->set('services.whatsapp.assistant.number', '5520999990000');

        Queue::fake();
    }

    // -------------------------------------------------------------- the move

    public function test_a_known_number_is_asked_and_moves_on_trocar(): void
    {
        $old = $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);

        $this->assertSaid($old, fn (string $text) => str_contains($text, 'TROCAR')
            && str_contains($text, 'Equipe Nova')
            && str_contains($text, 'Minha Empresa'));

        // Asked, not moved.
        $this->assertSame($old->organization_id, $this->sender()->organization_id);

        $this->reply('TROCAR');

        $new = $this->sender();

        $this->assertSame($invite->organization_id, $new->organization_id);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSoftDeleted('users', ['id' => $old->id]);
        $this->assertSaid($new, fn (string $text) => str_contains($text, 'Equipe Nova'));
    }

    /**
     * The name and the handset go along. The role, the password, the hardened
     * mode and the address do not, and the old organization stays as it was.
     */
    public function test_the_move_carries_the_name_and_the_handset_and_nothing_else(): void
    {
        $old = $this->person(['role' => UserRole::Admin, 'password' => 'senha-forte-123', 'email' => 'ana@empresa.example']); // gitleaks:allow (test password)
        $old->forceFill(['whatsapp_two_factor' => true])->save();

        Tenancy::runFor($old->organization_id, fn () => Customer::create([
            'name' => 'Cliente da Minha Empresa',
            'assigned_to' => $old->id,
            'created_by' => $old->id,
        ]));

        $this->move($old, $this->inviteTo('Equipe Nova'));

        $new = $this->sender();

        $this->assertSame($old->name, $new->name);
        $this->assertSame(UserRole::Salesperson, $new->role);
        $this->assertNull($new->password);
        $this->assertNull($new->email);
        $this->assertFalse($new->whatsapp_two_factor);
        $this->assertTrue($new->hasVerifiedWhatsapp());

        // Left standing, with its data: a mistaken move must not be data loss.
        Tenancy::runFor($old->organization_id, function () {
            $this->assertNotNull(Organization::find(Tenancy::current()?->id));
            $this->assertSame(1, Customer::count());
        });
    }

    /**
     * A known handset's `ENTRAR <code>` used to reach the assistant: no join,
     * no explanation.
     */
    public function test_entrar_from_a_known_number_never_reaches_the_classifier(): void
    {
        $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);
        $this->reply('ENTRAR');

        Queue::assertNotPushed(HandleAssistantCommand::class);
    }

    public function test_a_bare_entrar_says_where_the_account_is_and_moves_nothing(): void
    {
        $person = $this->person();

        $this->reply('ENTRAR');

        $this->assertSaid($person, fn (string $text) => str_contains($text, 'Minha Empresa') && str_contains($text, 'link do convite'));
        $this->assertFalse(app(MoveToOrganization::class)->isPending($person));
    }

    public function test_a_code_for_the_organization_already_joined_is_said_so(): void
    {
        $person = $this->person();
        $invite = $this->inviteTo(organization: Organization::find($person->organization_id));

        $this->reply('ENTRAR '.$invite->code);

        $this->assertSaid($person, fn (string $text) => str_contains($text, 'Você já faz parte da equipe'));
        $this->assertFalse(app(MoveToOrganization::class)->isPending($person));
    }

    public function test_a_dead_code_is_said_so(): void
    {
        $person = $this->person();
        $invite = $this->inviteTo('Equipe Nova');
        Tenancy::runFor($invite->organization_id, fn () => $invite->update(['revoked_at' => now()]));

        $this->reply('ENTRAR '.$invite->code);

        $this->assertSaid($person, fn (string $text) => str_contains($text, 'não está mais válido'));
        $this->assertFalse(app(MoveToOrganization::class)->isPending($person));
    }

    // ---------------------------------------------------------------- TROCAR

    /**
     * With nothing pending it is ordinary text and takes the ordinary path.
     */
    public function test_trocar_without_a_pending_request_is_ordinary_text(): void
    {
        $person = $this->person();

        $this->reply('TROCAR');

        Queue::assertPushed(HandleAssistantCommand::class);
        $this->assertSame($person->id, $this->sender()->id);
    }

    /**
     * `Cache::pull()` first: a redelivered TROCAR — the same message again —
     * cannot run the move twice, and a new one after it has run is just text.
     */
    public function test_trocar_runs_once(): void
    {
        $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);
        $this->reply('TROCAR', messageId: 'wamid.TROCAR');

        $new = $this->sender();

        // Recorded where a redelivery will look — the new account's
        // organization. Asserted before redelivering: recorded under the old
        // one, the redelivery collides with it on the global unique index,
        // and inside the test's transaction that waits instead of failing.
        Tenancy::runFor($new->organization_id, fn () => $this->assertTrue(
            AssistantMessage::where('wa_message_id', 'wamid.TROCAR')->exists(),
        ));

        $this->reply('TROCAR', messageId: 'wamid.TROCAR');
        $this->reply('TROCAR');

        $this->assertSame($new->id, $this->sender()->id);
        $this->assertSame(1, User::withoutGlobalScope('organization')->where('organization_id', $invite->organization_id)->where('name', $new->name)->count());
    }

    /**
     * A bare "sim" borrows the word that confirms a draft. A step that cannot
     * be undone from the handset does not.
     */
    public function test_sim_does_not_confirm_a_move(): void
    {
        $old = $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);
        $this->reply('sim');

        $this->assertSame($old->id, $this->sender()->id);
    }

    /**
     * Re-read at TROCAR, not trusted from the question ten minutes earlier.
     */
    public function test_a_link_replaced_while_waiting_does_not_move_anybody(): void
    {
        $old = $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);
        Tenancy::runFor($invite->organization_id, fn () => $invite->update(['revoked_at' => now()]));
        $this->reply('TROCAR');

        $this->assertSame($old->id, $this->sender()->id);
        $this->assertSaid($old, fn (string $text) => str_contains($text, 'foi trocado'));
    }

    public function test_the_request_expires_after_ten_minutes(): void
    {
        $old = $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);
        $this->travel(MoveToOrganization::PENDING_TTL_MINUTES + 1)->minutes();
        $this->reply('TROCAR');

        $this->assertSame($old->id, $this->sender()->id);
    }

    // ------------------------------------------------------- the leaving rule

    public function test_an_administrator_with_another_administrator_moves(): void
    {
        $old = $this->person(['role' => UserRole::Admin]);
        User::factory()->admin()->create(['organization_id' => $old->organization_id]);

        $this->move($old, $this->inviteTo('Equipe Nova'));

        $this->assertNotSame($old->id, $this->sender()->id);
    }

    public function test_a_salesperson_moves(): void
    {
        $old = $this->person(['role' => UserRole::Salesperson]);
        User::factory()->admin()->create(['organization_id' => $old->organization_id]);

        $this->move($old, $this->inviteTo('Equipe Nova'));

        $this->assertNotSame($old->id, $this->sender()->id);
    }

    /**
     * The test account — the case this exists for. The organization is left
     * empty, which the team screen never allows and the move does.
     */
    public function test_the_only_member_moves(): void
    {
        $old = $this->person(['role' => UserRole::Admin]);

        $this->move($old, $this->inviteTo('Equipe Nova'));

        $this->assertNotSame($old->id, $this->sender()->id);
        $this->assertSoftDeleted('users', ['id' => $old->id]);
    }

    public function test_the_sole_administrator_of_a_team_is_refused(): void
    {
        $old = $this->person(['role' => UserRole::Admin]);
        User::factory()->create(['organization_id' => $old->organization_id, 'role' => UserRole::Salesperson]);

        $this->reply('ENTRAR '.$this->inviteTo('Equipe Nova')->code);
        $this->reply('TROCAR');

        $this->assertSame($old->id, $this->sender()->id);
        $this->assertSaid($old, fn (string $text) => str_contains($text, 'única pessoa administradora'));
    }

    /**
     * Their login handset is the line: it would stay in the old WABA,
     * recording customers for somebody who now signs in elsewhere.
     */
    public function test_a_person_who_owns_a_connected_line_is_refused(): void
    {
        $old = $this->person();
        User::factory()->admin()->create(['organization_id' => $old->organization_id]);
        $this->connectLine($old, ownedBy: $old);

        $this->reply('ENTRAR '.$this->inviteTo('Equipe Nova')->code);
        $this->reply('TROCAR');

        $this->assertSame($old->id, $this->sender()->id);
        $this->assertSaid($old, fn (string $text) => str_contains($text, 'Desconecte o WhatsApp'));
    }

    public function test_an_organization_left_empty_with_a_connected_account_is_refused(): void
    {
        $old = $this->person(['role' => UserRole::Admin]);
        $this->connectLine($old, ownedBy: null);

        $this->reply('ENTRAR '.$this->inviteTo('Equipe Nova')->code);
        $this->reply('TROCAR');

        $this->assertSame($old->id, $this->sender()->id);
        $this->assertSaid($old, fn (string $text) => str_contains($text, 'Desconecte o WhatsApp'));
    }

    /**
     * Checked again at TROCAR: the state can change in ten minutes.
     */
    public function test_the_rule_is_read_again_at_trocar(): void
    {
        $old = $this->person(['role' => UserRole::Admin]);

        $this->reply('ENTRAR '.$this->inviteTo('Equipe Nova')->code);
        User::factory()->create(['organization_id' => $old->organization_id, 'role' => UserRole::Salesperson]);
        $this->reply('TROCAR');

        $this->assertSame($old->id, $this->sender()->id);
    }

    /**
     * The exception belongs to the move alone: the ordinary removal still
     * refuses to take an organization's last administrator — the team screen's
     * own guard, below its policy.
     */
    public function test_the_ordinary_removal_still_refuses_to_empty_an_organization(): void
    {
        $admin = $this->person(['role' => UserRole::Admin]);

        Tenancy::runFor($admin->organization_id, function () use ($admin) {
            $this->expectException(ValidationException::class);

            app(RemoveMember::class)->handle($admin);
        });
    }

    // ------------------------------------------------- join first, remove second

    /**
     * If retiring the old row fails, the person has two accounts and the
     * handset on the new one — never none.
     */
    public function test_a_failed_removal_leaves_two_accounts_never_none(): void
    {
        Exceptions::fake();

        $this->app->bind(RemoveMember::class, fn () => new class(app(EndLinkedDevices::class), app(ConvertColleagueThreads::class)) extends RemoveMember
        {
            public function handle(User $member): void
            {
                throw new RuntimeException('removal failed');
            }

            public function retireLastMember(User $member): void
            {
                throw new RuntimeException('removal failed');
            }
        });

        $old = $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);
        $this->reply('TROCAR');

        $new = $this->sender();

        $this->assertSame($invite->organization_id, $new->organization_id);
        $this->assertNotSoftDeleted('users', ['id' => $old->id]);
        Exceptions::assertReported(RuntimeException::class);
    }

    /**
     * The order, proved from the other side: when the first half fails,
     * nothing has been taken away yet. Remove first and this person would have
     * no account at all.
     */
    public function test_a_failed_join_leaves_the_old_account_as_it_was(): void
    {
        Exceptions::fake();

        $this->app->bind(JoinOrganization::class, fn () => new class extends JoinOrganization
        {
            public function handle(OrganizationInvite $invite, string $name): User
            {
                throw new RuntimeException('join failed');
            }
        });

        $old = $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->reply('ENTRAR '.$invite->code);
        $this->reply('TROCAR');

        $this->assertSame($old->id, $this->sender()->id);
        $this->assertNotSoftDeleted('users', ['id' => $old->id]);
        $this->assertSaid($old, fn (string $text) => str_contains($text, 'nada mudou'));
        Exceptions::assertReported(RuntimeException::class);
    }

    /**
     * Everything the old row's sessions held ends. Guards are forgotten between
     * the move and the assertion — the guard memoizes the user it resolved.
     */
    public function test_the_old_rows_sessions_end(): void
    {
        $old = $this->person();

        Auth::guard('web')->login($old);
        $this->get(route('profile.show', $old))->assertOk();

        $this->move($old, $this->inviteTo('Equipe Nova'));

        $this->app['auth']->forgetGuards();
        $this->get(route('profile.show', $old))->assertRedirect(route('login.create'));
    }

    /**
     * A move takes the handset across organizations on purpose. Reporting it
     * as a change of hands would put a false alarm in the log on every move.
     */
    public function test_a_move_is_not_reported_as_a_handset_changing_hands(): void
    {
        Exceptions::fake();

        $this->move($this->person(), $this->inviteTo('Equipe Nova'));

        Exceptions::assertNotReported(WhatsappNumberReassigned::class);
    }

    // ------------------------------------------------------------- cost & web

    public function test_its_messages_are_metered_as_a_change_of_organization(): void
    {
        $this->person();

        $this->reply('ENTRAR');

        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->feature === UsageFeature::OrganizationMove);
    }

    /**
     * Every answer is a billed message, so a handset repeating the request
     * stops being answered.
     */
    public function test_the_request_is_throttled_per_person(): void
    {
        $person = $this->person();

        foreach (range(1, 7) as $attempt) {
            $this->reply('ENTRAR');
        }

        Queue::assertPushed(SendAccessNotice::class, 5);

        RateLimiter::clear('organization-move-request:'.$person->id);
    }

    public function test_the_join_page_tells_a_member_they_are_already_there(): void
    {
        $person = $this->person();
        $invite = $this->inviteTo(organization: Organization::find($person->organization_id));

        $this->actingAs($person)
            ->get(route('join.create', $invite->code))
            ->assertOk()
            ->assertSee('Você já faz parte dessa equipe');
    }

    /**
     * Signed in elsewhere: no form, which would make a second account rather
     * than a move — the same WhatsApp button a stranger gets.
     */
    public function test_the_join_page_sends_somebody_signed_in_elsewhere_to_the_handset(): void
    {
        $person = $this->person();
        $invite = $this->inviteTo('Equipe Nova');

        $this->actingAs($person)
            ->get(route('join.create', $invite->code))
            ->assertOk()
            ->assertSee($invite->whatsappUrl(), false)
            ->assertDontSee('id="join-form"', false);
    }

    // ---------------------------------------------------------------- helpers

    private function person(array $attributes = []): User
    {
        $organization = Organization::factory()->create(['name' => 'Minha Empresa']);

        return User::factory()->create($attributes + [
            'organization_id' => $organization->id,
            'role' => UserRole::Admin,
            'password' => null,
            'whatsapp_number' => self::HANDSET,
            'whatsapp_verified_at' => now(),
        ]);
    }

    private function inviteTo(string $name = 'Equipe Nova', ?Organization $organization = null): OrganizationInvite
    {
        $organization ??= Organization::factory()->create(['name' => $name]);

        return Tenancy::runFor($organization->id, function () use ($organization) {
            $admin = User::factory()->admin()->create(['organization_id' => $organization->id]);

            return OrganizationInvite::create([
                'organization_id' => $organization->id,
                'code' => Str::upper(Str::random(12)),
                'created_by' => $admin->id,
            ]);
        });
    }

    private function connectLine(User $member, ?User $ownedBy): void
    {
        Tenancy::runFor($member->organization_id, function () use ($member, $ownedBy) {
            $account = WhatsappAccount::create([
                'user_id' => $member->id,
                'waba_id' => 'WABA-'.$member->id,
                'access_token' => 'token',
            ]);

            WhatsappNumber::create([
                'whatsapp_account_id' => $account->id,
                'user_id' => $ownedBy?->id,
                'phone_number_id' => 'NUMBER-'.$member->id,
                'display_phone_number' => '+55 20 3333-3333',
            ]);
        });
    }

    private function move(User $person, OrganizationInvite $invite): void
    {
        $this->reply('ENTRAR '.$invite->code);
        $this->reply('TROCAR');
    }

    /**
     * Whoever the handset resolves to now.
     */
    private function sender(): User
    {
        return User::forWhatsappNumber(self::HANDSET);
    }

    private function assertSaid(User $to, callable $matches): void
    {
        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->userId === $to->id && $matches($job->text));
    }

    /**
     * One inbound message, through the real webhook job.
     */
    private function reply(string $text, ?string $messageId = null): void
    {
        (new ProcessWhatsAppWebhook([
            'entry' => [[
                'id' => 'AKOP-PRO-WABA',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => 'ASSISTANT-NUMBER-ID'],
                        'messages' => [[
                            'id' => $messageId ?? 'wamid.'.uniqid(),
                            'from' => self::HANDSET,
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ]))->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));

        Tenancy::forget();
    }

    protected function tearDown(): void
    {
        foreach (User::withoutGlobalScope('organization')->withTrashed()->pluck('id') as $id) {
            RateLimiter::clear('organization-move-request:'.$id);
        }

        parent::tearDown();
    }
}
