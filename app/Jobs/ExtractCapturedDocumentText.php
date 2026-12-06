<?php

namespace App\Jobs;

use App\Actions\Media\ExtractDocumentText;
use App\Models\Interaction;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a captured document into plain text, once, so it can be found by what
 * is inside it — the same `ExtractDocumentText` the webhook's documents go
 * through in `StoreWhatsAppAttachment`.
 *
 * Its own job only because the file arrives on a request here, and a large PDF
 * is not something the person uploading should wait on. `ExtractDocumentText`
 * already swallows and reports a file it cannot parse, so there is no failure
 * state to record: the document is kept either way, and at worst it has no
 * searchable text.
 *
 * Tenant entered by hand: no request, `media` and `interactions` under RLS.
 */
class ExtractCapturedDocumentText implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $interactionId,
    ) {}

    public function handle(ExtractDocumentText $extract): void
    {
        Tenancy::runFor($this->organizationId, function () use ($extract) {
            $attachment = Interaction::find($this->interactionId)?->attachment();

            if ($attachment) {
                $extract->handle($attachment);
            }
        });
    }
}
