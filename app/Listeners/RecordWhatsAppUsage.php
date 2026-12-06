<?php

namespace App\Listeners;

use App\Enums\WhatsAppCategory;
use App\Events\WhatsAppMessageSent;
use App\Models\UsageEvent;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use App\Support\Usage\ServiceAllowance;
use App\Support\Usage\WhatsAppPricing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The WhatsApp half of the meter — the sibling of `RecordAiUsage`, and
 * deliberately built to the same shape.
 *
 * Everything that made the AI listener what it is applies unchanged: it must
 * never break the send it measures (`rescue()`), it refuses to write a row it
 * cannot attribute rather than inventing an owner, and it is idempotent on the
 * provider's own message id.
 *
 * What differs is who pays. A message to a customer leaves through the
 * organization's own WABA and lands on the organization's invoice from Meta;
 * everything the assistant sends leaves through AKOP Pro's number and lands on
 * ours. `UsageFeature::payer()` decides that, and the console shows the two
 * side by side without ever adding them.
 *
 * The figure is in reais and the first 1,000 service messages a number sends in
 * a month are free; both are decided here, at the moment the cost is frozen, by
 * {@see WhatsAppPricing} and {@see ServiceAllowance}.
 */
class RecordWhatsAppUsage
{
    public function handle(WhatsAppMessageSent $event): void
    {
        rescue(fn () => $this->record($event));
    }

    private function record(WhatsAppMessageSent $event): void
    {
        $organization = Tenancy::current();
        $feature = Measured::current();
        $category = $feature?->whatsappCategory();

        // A null category is both "no feature at all" and "an AI feature left
        // over in the context", and the second is the one worth having: the
        // two meters share one channel, so without this a model call still in
        // scope would label a WhatsApp message as an AI call. Either way the
        // money is real and unattributed, so it is logged rather than dropped.
        if (! $organization || ! $category) {
            Log::warning('WhatsApp message not metered', [
                'wa_message_id' => $event->messageId,
                'wa_phone_number_id' => $event->phoneNumberId,
                'organization_id' => $organization?->id,
                'feature' => $feature?->value,
            ]);

            return;
        }

        // Already metered: the provider's own id says so. Checked before the
        // allowance is touched, because a redelivered event that counted again
        // would use up a free message it never sent.
        if ($event->messageId && UsageEvent::where('invocation_id', $event->messageId)->exists()) {
            return;
        }

        // One transaction, so a row that fails to write takes its count with it.
        DB::transaction(function () use ($event, $organization, $feature, $category) {
            // Only service messages have an allowance, and it is the cost that
            // depends on it — which is why the count happens here, at the one
            // moment the figure is frozen.
            $withinAllowance = $category === WhatsAppCategory::Service
                && ServiceAllowance::consume($event->phoneNumberId, now());

            UsageEvent::create([
                'organization_id' => $organization->id,
                'user_id' => Measured::user(),
                'feature' => $feature,
                'kind' => $feature->kind(),
                'payer' => $feature->payer(),
                'provider' => 'meta',
                'units' => WhatsAppPricing::units($category, $event->phoneNumberId, $withinAllowance),
                'cost_micros' => WhatsAppPricing::costMicros($category, $withinAllowance),
                'currency' => WhatsAppPricing::currency(),
                'price_version' => config('akop.usage.version'),
                'invocation_id' => $event->messageId,
                'occurred_at' => now(),
            ]);
        });
    }
}
