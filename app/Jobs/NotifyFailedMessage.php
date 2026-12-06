<?php

namespace App\Jobs;

use App\Actions\Assistant\NotifySeller;
use App\Enums\AssistantNotice;
use App\Enums\MessageStatus;
use App\Models\Interaction;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells a salesperson that a message they believe they sent never arrived.
 *
 * This is the failure the app is uniquely placed to catch. WhatsApp shows one
 * tick and moves on; the salesperson reads the thread as answered and waits for
 * a reply that cannot come, because the 24h window closed, the number was wrong
 * or the token died mid-conversation. Nothing on their screen distinguishes
 * that from a customer who simply has not written back yet.
 *
 * Queued rather than sent inline from the webhook: Meta expects its 200 within
 * seconds, and a Graph call to send a template does not fit in that budget.
 */
class NotifyFailedMessage implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $interactionId,
    ) {}

    public function handle(NotifySeller $notify): void
    {
        Tenancy::runFor($this->organizationId, fn () => $this->run($notify));
    }

    private function run(NotifySeller $notify): void
    {
        // Explicit eager load. A single-row fetch does not arm strict mode
        // (CLAUDE.md), so a missing `with()` here would lazy-load in silence on
        // exactly the code path that has no request to notice it.
        $interaction = Interaction::with(['user', 'customer'])->find($this->interactionId);

        // Deleted between the webhook and the worker, or the customer went with
        // it. Nothing to report and nobody to report it to.
        if (! $interaction?->user || ! $interaction->customer) {
            return;
        }

        // Re-read rather than trust the dispatch: receipts arrive out of order
        // and Meta redelivers, so a `failed` seen at webhook time can be stale
        // by the time this runs. Telling someone a delivered message failed is
        // worse than staying quiet.
        if ($interaction->deliveryStatus() !== MessageStatus::Failed) {
            return;
        }

        $notify->handle($interaction->user, AssistantNotice::FailedMessage, [
            explode(' ', $interaction->user->name)[0],
            $interaction->customer->name,
            $this->reason($interaction),
        ], $interaction->customer_id);
    }

    /**
     * Meta's own explanation when it gave one, in the salesperson's words when
     * it did not.
     *
     * Never empty and never multi-line: it fills a template parameter, and
     * `SendWhatsAppTemplate` rejects a line break outright rather than let Meta
     * refuse the send hours later.
     */
    private function reason(Interaction $interaction): string
    {
        $error = trim((string) $interaction->deliveryError());

        if (blank($error)) {
            return 'o WhatsApp não informou o motivo';
        }

        return str($error)->squish()->limit(120)->value();
    }
}
