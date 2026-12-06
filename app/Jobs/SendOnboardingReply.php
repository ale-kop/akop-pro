<?php

namespace App\Jobs;

use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Models\WhatsappOnboarding;
use App\Support\WithoutTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One line of a sign-up conversation, on its way out.
 *
 * A job rather than a send inside `RecordAssistantEvent`, for the reason
 * `HandleAssistantCommand` already gives: that code runs inside
 * `ProcessWhatsAppWebhook`, which has `tries = 3`, so a hiccup at Meta would
 * replay the entire webhook payload — including the customer conversations that
 * happened to arrive in the same delivery.
 *
 * On the `webhooks` lane, and it belongs there rather than on `default` for the
 * same reason inbound messages do: somebody is holding a phone waiting for the
 * next question, and `default` is where a 220-second reading lives. The work
 * itself is one HTTP call, which is what makes it a fair neighbour on a lane
 * whose whole purpose is to be free when something arrives.
 *
 * **Not metered through `Measured`, and that is a limitation rather than an
 * oversight.** `usage_events` is under RLS and every row needs an organization;
 * a sign-up conversation by definition does not have one for most of its life.
 * What replaces it is `whatsapp_onboardings.replies_sent` — see that migration
 * for why the count has to exist before 2026-10-01 rather than after.
 *
 * Even the completion message, which *does* have an organization by then, is
 * counted there rather than billed to the new tenant: what it cost to acquire a
 * customer is AKOP Pro's own number, and putting it on that organization's
 * first invoice would be charging them for their own sign-up.
 */
class SendOnboardingReply implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'webhooks';

    public int $timeout = 30;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    /**
     * @param  int|null  $onboardingId  null for the cold hint, which answers a
     *                                  handset that has no conversation yet
     */
    public function __construct(
        public readonly ?int $onboardingId,
        public readonly string $whatsappNumber,
        public readonly string $text,
    ) {
        $this->onQueue(self::QUEUE);
    }

    #[WithoutTenant('The row it counts against lives in `whatsapp_onboardings`, which is outside RLS precisely because for most of its life it predates the organization it will create.')]
    public function handle(SendWhatsAppMessage $sender): void
    {
        // Free-form rather than a template, and legitimately so: this only ever
        // answers somebody who has just written to us, which is what holds the
        // 24h window open. Free until 2026-10-01 and billed at the service rate
        // afterwards.
        //
        // `handle()` and not `from()`: it goes out on AKOP Pro's own number, and
        // recording it as an Interaction would open a customer whose phone is
        // the salesperson's own — the hazard `SendAssistantReply` spells out.
        $sender->handle(
            $this->whatsappNumber,
            $this->text,
            config('services.whatsapp.assistant.phone_number_id'),
            config('services.whatsapp.assistant.token'),
        );

        // After the send and non-throwing, deliberately. The message is already
        // delivered by the time this runs, so an exception here would fail the
        // job, retry it, and send the same question twice. Bookkeeping must
        // never be able to duplicate a send — the same order and the same
        // reasoning as `SendAssistantReply`.
        if ($this->onboardingId === null) {
            return;
        }

        rescue(fn () => WhatsappOnboarding::whereKey($this->onboardingId)
            ->increment('replies_sent'), report: false);
    }

    /**
     * A sign-up that stops mid-conversation looks, from the other side, like
     * being ignored — and there is nobody to tell, because the person has no
     * account yet and no support channel but the number that went quiet.
     *
     * No tenant is set: this writes nothing under a policy, and for most of
     * these there is no organization to enter.
     */
    #[WithoutTenant('A log line, and the same organization-less sign-up path as handle().')]
    public function failed(?Throwable $exception): void
    {
        Log::error('A WhatsApp sign-up reply was not delivered.', [
            'onboarding_id' => $this->onboardingId,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
