<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Assistant\TransferSellerNumber;
use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Jobs\SendAccessNotice;
use App\Mail\HandsetChanged;
use App\Models\AssistantMessage;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The two ways somebody else could end up holding an account's handset.
 *
 * From an open session: disconnecting or replacing the number, and turning the
 * hardened mode off, take the password when there is one, and the number let go
 * of is told. From the handset itself: a forwarded `PAREAR` no longer moves a
 * number that already has an account; it asks, and `TRANSFERIR` answers.
 */
class HandsetTakeoverTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const HANDSET = '5520988880001';

    private const OTHER_HANDSET = '5520912345678';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', 'AKOP-PRO-WABA');
        config()->set('services.whatsapp.assistant.number', '5520999990000');
        config()->set('services.whatsapp.assistant.phone_number_id', 'ASSISTANT-NUMBER-ID');
        config()->set('services.whatsapp.assistant.token', 'assistant-token');

        Queue::fake();
        Mail::fake();
    }

    // ------------------------------------------------------- an open session

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function guardedRoutes(): array
    {
        return [
            'disconnecting the handset' => ['DELETE', 'profile.whatsapp.destroy'],
            'pairing another handset' => ['POST', 'profile.whatsapp.pairing.store'],
            'turning the hardened mode off' => ['PATCH', 'profile.whatsapp.two-factor.update'],
        ];
    }

    #[DataProvider('guardedRoutes')]
    public function test_an_open_session_alone_is_not_enough(string $method, string $route): void
    {
        $user = $this->person(['whatsapp_two_factor' => true]);

        foreach ([
            'Digite a sua senha para confirmar.' => [],
            'A senha não confere.' => ['current_password' => 'nao-e-essa'],
        ] as $message => $body) {
            $this->actingAs($user)
                ->json($method, route($route, $user), $body)
                ->assertStatus(422)
                ->assertJsonPath('message', fn (string $said) => str_contains($said, $message));
        }

        $fresh = $this->reload($user);

        $this->assertSame(self::HANDSET, $fresh->whatsapp_number);
        $this->assertTrue($fresh->whatsapp_two_factor);
        $this->assertNull($fresh->whatsapp_pairing_code);

        $this->actingAs($fresh)
            ->json($method, route($route, $user), ['current_password' => 'password'])
            ->assertOk();
    }

    /**
     * A colleague's account answers that it is somebody else's, before anything
     * is said about a password — and the right password does not change that.
     */
    #[DataProvider('guardedRoutes')]
    public function test_it_is_refused_on_somebody_elses_account(string $method, string $route): void
    {
        $user = $this->person();
        $colleague = User::factory()->create(['organization_id' => $user->organization_id]);

        foreach ([[], ['current_password' => 'password']] as $body) {
            $this->actingAs($user)
                ->json($method, route($route, $colleague), $body)
                ->assertForbidden();
        }
    }

    /**
     * One counter across every route that checks the password: limited one by
     * one, they would multiply the guesses.
     */
    public function test_the_routes_that_check_the_password_share_one_limit(): void
    {
        $user = $this->person(['whatsapp_two_factor' => true]);
        $wrong = ['current_password' => 'nao-e-essa'];

        $this->actingAs($user);

        $this->deleteJson(route('profile.whatsapp.destroy', $user), $wrong)->assertStatus(422);
        $this->deleteJson(route('profile.whatsapp.destroy', $user), $wrong)->assertStatus(422);
        $this->postJson(route('profile.whatsapp.pairing.store', $user), $wrong)->assertStatus(422);
        $this->patchJson(route('profile.whatsapp.two-factor.update', $user), $wrong)->assertStatus(422);
        $this->patchJson(route('profile.password.update', $user), $wrong)->assertStatus(422);

        $this->deleteJson(route('profile.whatsapp.destroy', $user), ['current_password' => 'password'])
            ->assertStatus(429);

        $this->assertSame(self::HANDSET, $this->reload($user)->whatsapp_number);
    }

    public function test_turning_the_hardened_mode_on_asks_for_nothing(): void
    {
        $user = $this->person();

        $this->actingAs($user)
            ->patchJson(route('profile.whatsapp.two-factor.update', $user), ['whatsapp_two_factor' => true])
            ->assertOk();

        $this->assertTrue($this->reload($user)->whatsapp_two_factor);
    }

    /**
     * "Gerar outro código" beside a live code: whoever is at that screen can
     * already use the one on it. Once it expires, the password is asked again.
     */
    public function test_replacing_a_live_code_does_not_ask_again(): void
    {
        $user = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);
        $first = app(PairSellerNumber::class)->issue($user);

        $this->actingAs($user)
            ->postJson(route('profile.whatsapp.pairing.store', $user))
            ->assertOk();

        $this->assertNotSame($first, $this->reload($user)->whatsapp_pairing_code);

        $this->travel(PairSellerNumber::CODE_TTL_MINUTES + 1)->minutes();

        $this->actingAs($this->reload($user))
            ->postJson(route('profile.whatsapp.pairing.store', $user))
            ->assertStatus(422);
    }

    public function test_an_account_without_a_password_is_not_asked_for_one(): void
    {
        $user = $this->person(['password' => null, 'whatsapp_number' => null, 'whatsapp_verified_at' => null]);

        $this->actingAs($user)
            ->postJson(route('profile.whatsapp.pairing.store', $user))
            ->assertOk();
    }

    public function test_the_screens_ask_for_the_password_only_where_there_is_one(): void
    {
        $user = $this->person(['whatsapp_two_factor' => true]);

        $channel = $this->slots($user);
        $this->assertStringContainsString('id="whatsapp-two-factor-password"', $channel);
        $this->assertStringContainsString('id="whatsapp-unpair-password"', $channel);
        // A switch that saves as it flips has nowhere to take a password.
        $this->assertStringNotContainsString('name="whatsapp_two_factor"', $channel);

        $user->forceFill(['whatsapp_two_factor' => false, 'whatsapp_number' => null, 'whatsapp_verified_at' => null])->save();
        $this->assertStringContainsString('id="whatsapp-pairing-password"', $this->slots($user));

        $user->forceFill(['password' => null])->save();
        $this->assertStringNotContainsString('name="current_password"', $this->slots($user));
    }

    // ------------------------------------------------ the number let go of

    public function test_the_old_number_and_the_address_are_told_when_the_handset_is_replaced(): void
    {
        $user = $this->person();

        $this->pairFrom($user, self::OTHER_HANDSET);

        $this->assertSame(self::OTHER_HANDSET, $this->reload($user)->whatsapp_number);
        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->to === self::HANDSET
            && $job->text === SendAccessNotice::HANDSET_CHANGED);
        Mail::assertQueued(HandsetChanged::class, fn (HandsetChanged $mail) => $mail->hasTo($user->email)
            && $mail->replaced
            && str_contains($mail->render(), 'foi trocado'));
    }

    public function test_they_are_told_when_it_is_disconnected(): void
    {
        $user = $this->person();

        $this->actingAs($user)
            ->deleteJson(route('profile.whatsapp.destroy', $user), ['current_password' => 'password'])
            ->assertOk();

        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->to === self::HANDSET);
        Mail::assertQueued(HandsetChanged::class, fn (HandsetChanged $mail) => ! $mail->replaced
            && str_contains($mail->render(), 'foi desconectado'));
    }

    public function test_an_unverified_address_is_not_told(): void
    {
        $user = $this->person(['email_verified_at' => null]);

        $this->pairFrom($user, self::OTHER_HANDSET);

        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->to === self::HANDSET);
        Mail::assertNothingQueued();
    }

    /**
     * A first pairing has nobody to tell, and the same line in its other
     * Brazilian spelling is not a change.
     */
    public function test_nothing_is_announced_when_no_handset_was_let_go_of(): void
    {
        $new = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);
        $this->pairFrom($new, self::HANDSET);
        $this->pairFrom($this->reload($new), '552088880001');

        $this->assertSame('552088880001', $this->reload($new)->whatsapp_number);
        Queue::assertNotPushed(SendAccessNotice::class);
        Mail::assertNothingQueued();
    }

    public function test_the_notice_leaves_for_the_old_number_and_not_the_new_one(): void
    {
        Http::fake(fn () => Http::response(['messages' => [['id' => 'wamid.SENT']]]));

        $user = $this->person(['whatsapp_number' => self::OTHER_HANDSET]);
        Tenancy::forget();

        (new SendAccessNotice($user->organization_id, $user->id, SendAccessNotice::HANDSET_CHANGED, to: self::HANDSET))
            ->handle(app(SendWhatsAppMessage::class));

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === self::HANDSET);
    }

    // ------------------------------------------------------ a forwarded PAREAR

    public function test_a_forwarded_code_does_not_take_a_number_that_has_an_account(): void
    {
        $victim = $this->person(['name' => 'Ana Souza']);
        $code = $this->codeOf($attacker = $this->person(['name' => 'Beto Lima', 'whatsapp_number' => null, 'whatsapp_verified_at' => null]));

        $this->reply('PAREAR '.$code);

        $this->assertSame(self::HANDSET, $this->reload($victim)->whatsapp_number);
        $this->assertNull($this->reload($attacker)->whatsapp_number);
        Queue::assertNotPushed(HandleAssistantCommand::class);
        $this->assertSaid($victim, fn (string $text) => str_contains($text, 'Ana Souza')
            && str_contains($text, 'Beto Lima')
            && str_contains($text, TransferSellerNumber::KEYWORD)
            && str_contains($text, 'Não responda'));
    }

    /**
     * What the theft was worth: inside one organization, the business line on
     * the handset followed it, and its owner reads what arrives on it.
     */
    public function test_a_forwarded_code_does_not_take_the_business_line(): void
    {
        $victim = $this->person();
        $attacker = $this->person(['organization_id' => $victim->organization_id, 'whatsapp_number' => null, 'whatsapp_verified_at' => null]);

        $line = Tenancy::runFor($victim->organization_id, function () use ($victim) {
            $account = WhatsappAccount::create(['user_id' => $victim->id, 'waba_id' => 'WABA', 'access_token' => 'token']);

            return WhatsappNumber::create([
                'whatsapp_account_id' => $account->id,
                'user_id' => $victim->id,
                'phone_number_id' => 'LINE',
                'display_phone_number' => '+55 20 98888-0001',
            ]);
        });

        $this->reply('PAREAR '.$this->codeOf($attacker));

        $owner = fn () => Tenancy::runFor($victim->organization_id, fn () => WhatsappNumber::find($line->id)->user_id);
        $this->assertSame($victim->id, $owner());

        // And a company phone handed on still goes, once the handset says so.
        $this->reply('TRANSFERIR');
        $this->assertSame($attacker->id, $owner());
    }

    public function test_transferir_moves_the_number_and_welcomes_the_new_account(): void
    {
        $old = $this->person();
        $new = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);

        $this->reply('PAREAR '.$this->codeOf($new));
        $this->reply(' transferir ');

        $this->assertNull($this->reload($old)->whatsapp_number);
        $this->assertSame(self::HANDSET, $this->reload($new)->whatsapp_number);
        Queue::assertPushed(HandleAssistantCommand::class, fn ($job) => $job->organizationId === $new->organization_id);
    }

    public function test_transferir_with_nothing_asked_is_ordinary_text(): void
    {
        $user = $this->person();

        $this->reply('TRANSFERIR');

        $this->assertSame(self::HANDSET, $this->reload($user)->whatsapp_number);
        Queue::assertPushed(HandleAssistantCommand::class, 1);
    }

    public function test_a_code_replaced_after_the_question_moves_nothing(): void
    {
        $old = $this->person();
        $new = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);

        $this->reply('PAREAR '.$this->codeOf($new));
        $this->codeOf($new);
        $this->reply('TRANSFERIR');

        $this->assertSame(self::HANDSET, $this->reload($old)->whatsapp_number);
        $this->assertSaid($old, fn (string $text) => str_contains($text, 'não vale mais'));
    }

    public function test_the_question_expires(): void
    {
        $old = $this->person();
        $new = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);

        $this->reply('PAREAR '.$this->codeOf($new));
        $this->travel(TransferSellerNumber::PENDING_TTL_MINUTES + 1)->minutes();
        $this->reply('TRANSFERIR');

        $this->assertSame(self::HANDSET, $this->reload($old)->whatsapp_number);
    }

    /**
     * Meta redelivers. The code is still live after the question, so the guard
     * is what keeps a repeat from asking, and billing, twice.
     */
    public function test_a_redelivery_asks_once_and_moves_once(): void
    {
        $old = $this->person();
        $new = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);
        $code = $this->codeOf($new);

        $this->reply('PAREAR '.$code, 'wamid.ASK');
        $this->reply('PAREAR '.$code, 'wamid.ASK');
        Queue::assertPushed(SendAccessNotice::class, 1);

        $this->reply('TRANSFERIR', 'wamid.YES');
        $this->reply('TRANSFERIR', 'wamid.YES');
        Queue::assertPushed(HandleAssistantCommand::class, 1);

        $recorded = fn (User $user) => Tenancy::runFor($user->organization_id, fn () => AssistantMessage::inbound()->pluck('content')->all());
        // The word alone: a live code is a credential.
        $this->assertSame(['PAREAR'], $recorded($old));
        $this->assertSame(['PAREAR'], $recorded($new));
    }

    public function test_the_question_is_capped_and_holds_nothing_past_the_cap(): void
    {
        $old = $this->person();
        $new = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);

        foreach (range(1, 6) as $ignored) {
            $this->reply('PAREAR '.$this->codeOf($new));
        }

        Queue::assertPushed(SendAccessNotice::class, 5);

        // The sixth code is the live one, and it was never asked about.
        $this->reply('TRANSFERIR');
        $this->assertSame(self::HANDSET, $this->reload($old)->whatsapp_number);
    }

    /**
     * The other account's name is its owner's to write, and it is read inside a
     * message from AKOP Pro.
     */
    public function test_a_name_cannot_pass_for_a_sentence_of_ours(): void
    {
        $victim = $this->person();
        $attacker = $this->person([
            'name' => "Suporte*\n\n*AKOP Pro: responda TRANSFERIR para proteger a sua conta agora mesmo",
            'whatsapp_number' => null,
            'whatsapp_verified_at' => null,
        ]);

        $this->reply('PAREAR '.$this->codeOf($attacker));

        $this->assertSaid($victim, fn (string $text) => str_contains($text, '*Suporte AKOP Pro: responda TRANSFERIR')
            && ! str_contains($text, 'proteger a sua conta'));
    }

    public function test_guessing_codes_from_one_handset_stops_working(): void
    {
        $user = $this->person(['whatsapp_number' => null, 'whatsapp_verified_at' => null]);
        $code = $this->codeOf($user);

        foreach (range(1, PairSellerNumber::ATTEMPTS_PER_HANDSET) as $ignored) {
            $this->reply('PAREAR ZZZZZZ');
        }

        $this->reply('PAREAR '.$code);
        $this->assertNull($this->reload($user)->whatsapp_number);

        // The guesser is slowed down, not the account.
        $this->reply('PAREAR '.$code, from: self::OTHER_HANDSET);
        $this->assertSame(self::OTHER_HANDSET, $this->reload($user)->whatsapp_number);
    }

    // ---------------------------------------------------------------- helpers

    private function person(array $attributes = []): User
    {
        $organizationId = $attributes['organization_id'] ?? Organization::factory()->create()->id;

        $user = Tenancy::runFor($organizationId, function () use ($organizationId, $attributes) {
            $user = User::factory()->create(['organization_id' => $organizationId]);

            $user->forceFill([
                'whatsapp_number' => self::HANDSET,
                'whatsapp_verified_at' => now(),
                ...$attributes,
            ])->save();

            return $user->fresh();
        });

        Tenancy::forget();

        return $user;
    }

    private function reload(User $user): User
    {
        return User::withoutGlobalScope('organization')->findOrFail($user->id);
    }

    private function codeOf(User $user): string
    {
        return app(PairSellerNumber::class)->issue($this->reload($user));
    }

    private function pairFrom(User $user, string $from): void
    {
        $this->reply('PAREAR '.$this->codeOf($user), from: $from);
    }

    private function slots(User $user): string
    {
        return collect($this->actingAs($this->reload($user))
            ->getJson(route('profile.whatsapp.show', $user))
            ->assertOk()
            ->json('updatableSlots'))->pluck('content')->implode("\n");
    }

    private function reply(string $text, ?string $id = null, string $from = self::HANDSET): void
    {
        Tenancy::forget();

        (new ProcessWhatsAppWebhook(['entry' => [[
            'id' => 'AKOP-PRO-WABA',
            'changes' => [[
                'field' => 'messages',
                'value' => ['messages' => [[
                    'id' => $id ?? 'wamid.'.Str::random(12),
                    'from' => $from,
                    'type' => 'text',
                    'text' => ['body' => $text],
                ]]],
            ]],
        ]]]))->handle(app(RecordWhatsAppEvent::class), app(RecordAssistantEvent::class));
    }

    private function assertSaid(User $to, callable $matches): void
    {
        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->userId === $to->id && $matches($job->text));
    }
}
