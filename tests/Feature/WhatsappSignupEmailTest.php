<?php

namespace Tests\Feature;

use App\Actions\Onboarding\AdvanceWhatsappOnboarding;
use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Jobs\SendOnboardingReply;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A WhatsApp sign-up's address, now that an address is optional contact data
 * and not a deadline on the account.
 *
 * It used to be one: the script asked for an address, and three days without
 * confirming it stopped the assistant answering the handset. An optional field
 * must not be able to switch the product off, so the gate is gone, and since
 * step 6 the script does not ask at all. What is left to hold: the assistant
 * answers whatever state the address is in — absent, unconfirmed, or left over
 * from the old deadline — and opening the signed password link confirms one.
 */
class WhatsappSignupEmailTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const ASSISTANT_WABA = 'AKOP-PRO-WABA';

    private const HANDSET = '5520988880001';

    private const EMAIL = 'ana@empresa.example';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.waba_id', self::ASSISTANT_WABA);
        config()->set('services.whatsapp.assistant.number', '5520999990000');
        config()->set('akop.onboarding.cold_reply', true);

        Queue::fake();
        Mail::fake();
    }

    public function test_the_assistant_answers_a_seller_whose_address_is_unconfirmed(): void
    {
        $this->completeSignup();
        $this->signedUp()->forceFill(['email' => self::EMAIL, 'email_verified_at' => null])->save();

        Queue::fake(); // drop the sign-up traffic, isolate what happens next

        $this->send('me manda o briefing do João');

        Queue::assertPushed(HandleAssistantCommand::class);
        Queue::assertNotPushed(SendOnboardingReply::class);
    }

    /**
     * Sellers the old gate had already silenced — their three days long gone —
     * start being answered again, which is the intent.
     */
    public function test_the_assistant_answers_a_seller_the_old_deadline_had_silenced(): void
    {
        $this->completeSignup();

        $this->signedUp()->forceFill([
            'email' => self::EMAIL,
            'email_verified_at' => null,
            'email_confirmation_code' => 'ABCDEF',
            'email_confirmation_expires_at' => now()->subDays(10),
        ])->save();

        Queue::fake();

        $this->send('me manda o briefing do João');

        Queue::assertPushed(HandleAssistantCommand::class);
    }

    public function test_the_assistant_answers_a_seller_with_no_address_at_all(): void
    {
        $this->completeSignup();

        $this->assertNull($this->signedUp()->email);

        Queue::fake();

        $this->send('me manda o briefing do João');

        Queue::assertPushed(HandleAssistantCommand::class);
    }

    /**
     * Whoever opens the real signed link has read the mail it came in, which
     * proves the address the same way a code would.
     */
    public function test_setting_the_password_confirms_the_email(): void
    {
        $this->completeSignup();
        $this->signedUp()->forceFill(['email' => self::EMAIL, 'email_verified_at' => null])->save();
        $user = $this->signedUp();

        Tenancy::forget();

        $this->postJson(URL::temporarySignedRoute(
            'invitation.create',
            now()->addDays(7),
            ['user' => $user->id],
        ), [
            'password' => 'uma-senha-qualquer',
            'password_confirmation' => 'uma-senha-qualquer',
        ])->assertOk();

        $this->assertSame(self::EMAIL, $this->signedUp()->mailableAddress());
    }

    private function signedUp(): User
    {
        return User::withoutGlobalScope('organization')->where('whatsapp_number', self::HANDSET)->firstOrFail();
    }

    private function completeSignup(): void
    {
        $this->send(AdvanceWhatsappOnboarding::KEYWORD);
        $this->send('Ana Souza');
    }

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

    protected function tearDown(): void
    {
        RateLimiter::clear('onboarding-hint:'.self::HANDSET);

        parent::tearDown();
    }
}
