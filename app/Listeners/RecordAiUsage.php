<?php

namespace App\Listeners;

use App\Enums\UsageFeature;
use App\Enums\UsageKind;
use App\Models\UsageEvent;
use App\Support\Tenancy;
use App\Support\Usage\AiPricing;
use App\Support\Usage\Experiment;
use App\Support\Usage\Measured;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\TranscriptionGenerated;
use Laravel\Ai\Responses\Data\TextUsage;

/**
 * The whole AI meter, in one place.
 *
 * `laravel/ai` dispatches `AgentPrompted` after every completed call, carrying
 * the real token counts the provider reported — so the cost is measured, not
 * estimated from character counts. Listening here rather than instrumenting
 * each service means the five features are covered by one file, and a sixth
 * added later is covered without anybody remembering to.
 *
 * **It must never break the call it measures.** A listener throwing propagates
 * out of the dispatcher and into the middle of `$agent->prompt(...)` — a
 * broken meter would take the reading down with it. Everything below the
 * entry points runs inside a `rescue()`: a missing price, a full disk or a
 * schema drift costs a row and a log line, never the product.
 */
class RecordAiUsage
{
    public function handleAgentPrompted(AgentPrompted $event): void
    {
        rescue(fn () => $this->record(
            invocationId: $event->invocationId,
            provider: $event->response->meta->provider,
            model: $event->response->meta->model,
            usage: $event->response->usage,
        ));
    }

    /**
     * Audio transcription — the one AI feature that cannot share the others'
     * provider (no Claude model takes audio input; see `config/services.php`).
     * Its usage is recorded the same way, and it is priced by the same table,
     * which today has no entry for it: OpenAI bills transcription by audio
     * duration rather than by token, so `cost_micros` lands null — the tokens
     * are kept and the report shows the call as unpriced instead of free.
     */
    public function handleTranscriptionGenerated(TranscriptionGenerated $event): void
    {
        rescue(fn () => $this->record(
            invocationId: $event->invocationId,
            provider: $event->provider->name(),
            model: $event->model,
            usage: $event->response->usage,
            feature: UsageFeature::Transcription,
        ));
    }

    private function record(
        string $invocationId,
        ?string $provider,
        ?string $model,
        TextUsage $usage,
        ?UsageFeature $feature = null,
    ): void {
        $organization = Tenancy::current();
        $feature ??= Measured::current();

        // The two meters name their feature through the same context, so the
        // one in scope is not necessarily an AI one: a WhatsApp send left in
        // place would otherwise label this call `customer_message` and bill a
        // model call to the organization. Treated as no feature at all, which
        // is what the check below already knows how to say.
        if ($feature?->kind() !== UsageKind::AiCall) {
            $feature = null;
        }

        // Both are the same class of bug and both are silent, so both are
        // logged rather than skipped quietly. No tenant means the write would
        // be rejected by the RLS policy anyway (and would land ownerless if it
        // were not) — the fix is upstream, in whatever called the model outside
        // an organization. No feature means a service called the model without
        // `Measured::as()`, so the money would be recorded with nothing to
        // attribute it to.
        if (! $organization || ! $feature) {
            Log::warning('AI call not metered', [
                'invocation_id' => $invocationId,
                'model' => $model,
                'organization_id' => $organization?->id,
                'feature' => $feature?->value,
            ]);

            return;
        }

        UsageEvent::updateOrCreate(
            // Idempotent on the provider's own call id: a listener that somehow
            // runs twice for one call cannot bill it twice. A *job* retry is a
            // second, genuinely billable call and arrives with its own id.
            ['invocation_id' => $invocationId],
            [
                'organization_id' => $organization->id,
                'user_id' => Measured::user(),
                'feature' => $feature,
                'kind' => $feature->kind(),
                'payer' => $feature->payer(),
                'provider' => $provider,
                'model' => $model,
                'units' => AiPricing::units($usage),
                'cost_micros' => AiPricing::costMicros($model, $usage),
                'currency' => AiPricing::CURRENCY,
                'price_version' => config('akop.usage.version'),
                // Null for the product's own calls; the run id for a call an
                // experiment made (`Experiment::as()`).
                'experiment' => Experiment::current(),
                'occurred_at' => now(),
            ],
        );
    }
}
