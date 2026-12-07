<?php

namespace App\Jobs;

use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Support\WhatsApp\SenderData;
use App\Support\WithoutTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meta expects a 200 within a few seconds and redelivers the event when it does
 * not get one. The controller answers immediately and the processing happens
 * here.
 *
 * One webhook URL serves every WABA, so this is also where the two worlds part.
 * `entry.id` is the WABA the event belongs to: our own means a salesperson is
 * writing to AKOP Pro, anything else is a customer's conversation. The split
 * has to happen *before* `RecordWhatsAppEvent` — that action turns every
 * inbound message into a Customer and an Interaction, so a salesperson texting
 * us would otherwise open a customer record whose phone is their own.
 */
class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Queueable;

    /**
     * The one queue in this application that is not `default`, and the reason is
     * head-of-line blocking rather than importance.
     *
     * Everything else queued here is work somebody asked for and is willing to
     * wait on: a next step takes up to 220 seconds, a transcription 180. This is
     * the opposite — an inbound message from a customer, which has to become a
     * `Customer` and an `Interaction` while the salesperson is still looking at
     * the conversation. Sharing one queue put a person's message behind whatever
     * AI call happened to start first, and `default` is deep enough at any
     * moment that "first" is not rare.
     *
     * The name is only half the fix: a separate lane means nothing unless a
     * process is dedicated to draining it, which is what the `akop-pro-webhooks`
     * program in `deploy/supervisor/akop-pro-queue.conf` is for.
     * `QueueConfigurationTest` asserts the two halves still name the same queue — they
     * are in different languages and nothing else would notice them diverging.
     */
    public const QUEUE = 'webhooks';

    public int $timeout = 60;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly array $payload,
    ) {
        $this->onQueue(self::QUEUE);
    }

    #[WithoutTenant('One payload can carry entries from several WABAs, so there is no single organization to enter. RecordWhatsAppEvent resolves and leaves a tenant per entry.')]
    public function handle(RecordWhatsAppEvent $record, RecordAssistantEvent $assistant): void
    {
        [$ours, $theirs] = $this->split();

        // Grouped back into one payload rather than looped: RecordWhatsAppEvent
        // resolves a tenant per entry and clears it in its own `finally`, and
        // calling it once keeps that contract exactly as it was.
        if ($theirs->isNotEmpty()) {
            $record->handle(['entry' => $theirs->all()]);
        }

        $ours->each(fn (array $entry) => $assistant->handle($entry));
    }

    /**
     * The only job here that had no `failed()`, and the only one whose failure
     * loses something nobody can ask for again.
     *
     * Meta redelivers while it is getting a non-200, but the controller answers
     * 200 immediately and queues this — so from Meta's side the event was
     * delivered, and there is nothing left to redeliver. Three exhausted
     * attempts mean a customer's message never became an `Interaction`, and the
     * only trace is a row in `failed_jobs` with the payload in it.
     *
     * `critical` because that row now has a shelf life: `queue:prune-failed`
     * forgets it after `akop.queue.failed_retention_days`. The log line is what
     * survives, and it carries the ids needed to tell which conversation went
     * missing without copying the message text into a log that is not the
     * tenant's.
     *
     * No `Tenancy::useId()`: this writes nothing to the database, and the job
     * has no single organization to enter — one payload can carry entries from
     * several WABAs, which is why `handle()` lets `RecordWhatsAppEvent` resolve
     * a tenant per entry instead.
     */
    #[WithoutTenant('Writes nothing to the database — a log line, with the entry ids the tenant would have been resolved from.')]
    public function failed(?Throwable $exception): void
    {
        Log::critical('Um evento do webhook do WhatsApp foi descartado.', [
            'entry_ids' => collect($this->payload['entry'] ?? [])
                ->pluck('id')
                ->all(),
            'exception' => $exception?->getMessage(),
        ]);
    }

    /**
     * @return array{0: Collection<int, array>, 1: Collection<int, array>}
     */
    private function split(): array
    {
        $assistantWaba = config('services.whatsapp.assistant.waba_id');

        // `filled()` is not defensive noise: with the config unset, a blank id
        // would equal a blank entry id and quietly route real customer
        // conversations into the assistant.
        [$ours, $theirs] = collect(SenderData::withoutNulBytes($this->payload['entry'] ?? []))
            ->partition(fn (array $entry) => filled($assistantWaba) && ($entry['id'] ?? null) === $assistantWaba);

        return [$ours->values(), $theirs->values()];
    }
}
