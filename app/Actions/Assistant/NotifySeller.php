<?php

namespace App\Actions\Assistant;

use App\Actions\LinkedDevice\LinkedDeviceCanary;
use App\Actions\WhatsApp\SendWhatsAppTemplate;
use App\Enums\AssistantNotice;
use App\Enums\NoticeSendOutcome;
use App\Enums\UsageFeature;
use App\Exceptions\WhatsAppApiException;
use App\Models\NoticeSend;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The only door a proactive WhatsApp notice leaves through.
 *
 * Every rule about *whether* AKOP Pro may message a salesperson lives here and
 * nowhere else — verified number, opt-in, throttle. Spread across the callers,
 * those checks drift: the digest would remember the opt-in and the delivery
 * alert would forget it, and the person who muted us would keep hearing from us
 * through whichever path was written last.
 *
 * Nothing here throws. A notice is a courtesy on top of work that already
 * succeeded; a failure to deliver one must never fail the job that produced it,
 * and Meta refusing a template is not a reason to retry the digest for every
 * other salesperson in the queue. That includes a timeout, which is not a
 * `WhatsAppApiException`: it used to escape from here with the throttle still
 * held, ending the morning digest for everybody after the person it hit.
 *
 * Every attempt past the checks leaves a {@see NoticeSend}, so what went out, per
 * notice and per person, is a query. How each ending is recorded:
 *
 * | Ending | `outcome` | Throttle |
 * |---|---|---|
 * | Meta answers 2xx | `accepted` (taken, not known delivered) | held |
 * | Meta answers an error | `refused` | released |
 * | Anything else thrown | `unknown` (it may have left) | released |
 *
 * Releasing on `unknown` means a repeat is possible, on purpose: a repeated
 * notice costs a template fee and a moment's irritation, a lost one costs what
 * the notice was for.
 */
class NotifySeller
{
    public function __construct(
        private readonly SendWhatsAppTemplate $template,
        private readonly LinkedDeviceCanary $canary,
    ) {}

    /**
     * @param  array<int, string>  $parameters
     * @param  ?int  $customerId  the customer the notice is about, if it is about one
     * @param  ?string  $template  the template at Meta, when the notice has more than one (the digest's, per count)
     * @return ?NoticeSend the send, when Meta accepted it
     */
    public function handle(User $seller, AssistantNotice $notice, array $parameters, ?int $customerId = null, ?string $template = null): ?NoticeSend
    {
        if (! $seller->wantsWhatsappNotices()) {
            return null;
        }

        // Cache::add is the atomic claim: it only writes when the key is absent,
        // so two workers racing on the same seller cannot both decide they are
        // the first. Same idiom as CheckWhatsAppTokens's silence alert.
        if (! Cache::add($notice->throttleKey($seller->id), true, $notice->throttle())) {
            return null;
        }

        // Entered here and not assumed: the row is under RLS, and a caller
        // standing in no tenant would have it refused in silence.
        return Tenancy::runFor($seller->organization_id, fn () => $this->send($seller, $notice, $parameters, $customerId, $template ?? $notice->template()));
    }

    /**
     * @param  array<int, string>  $parameters
     */
    private function send(User $seller, AssistantNotice $notice, array $parameters, ?int $customerId, string $template): ?NoticeSend
    {
        $send = null;

        try {
            $send = NoticeSend::create([
                'user_id' => $seller->id,
                'notice' => $notice,
                'customer_id' => $customerId,
                'outcome' => NoticeSendOutcome::Pending,
            ]);

            // AKOP Pro's own number and an approved UTILITY template: real
            // money, ours, spent on behalf of this seller's organization.
            $response = Measured::as(UsageFeature::NoticeTemplate, fn () => $this->template->handle(
                $seller->whatsapp_number,
                $template,
                $parameters,
                // The send's own id: the button opens `/aviso/{send}`.
                urlSuffix: (string) $send->getKey(),
            ), owner: $seller->id);

            $send->update([
                'outcome' => NoticeSendOutcome::Accepted,
                'wa_message_id' => $response['messages'][0]['id'] ?? null,
            ]);
        } catch (WhatsAppApiException $e) {
            // Releasing the throttle: the notice never reached anybody, and
            // holding the key would swallow the next attempt too — a template
            // pending approval would silently mute this notice for a whole day
            // rather than for the minutes it takes to get approved.
            $this->release($seller, $notice, $send, NoticeSendOutcome::Refused);

            Log::warning('Assistant notice not delivered', [
                'notice' => $notice->value,
                'user_id' => $seller->id,
                'organization_id' => $seller->organization_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        } catch (Throwable $e) {
            $this->release($seller, $notice, $send, NoticeSendOutcome::Unknown);

            report($e);

            return null;
        }

        // After the send and on its own: Meta has the message, and a failure
        // here must not turn an accepted notice into an unknown one.
        rescue(fn () => $this->canary->arm($seller));

        return $send;
    }

    /**
     * Each half on its own: with the database down, the throttle still has to
     * come off.
     */
    private function release(User $seller, AssistantNotice $notice, ?NoticeSend $send, NoticeSendOutcome $outcome): void
    {
        rescue(fn () => Cache::forget($notice->throttleKey($seller->id)));
        rescue(fn () => $send?->update(['outcome' => $outcome]));
    }
}
