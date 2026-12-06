<?php

namespace App\Jobs;

use App\Actions\Media\TranscribeAudio;
use App\Actions\WhatsApp\FetchInteractionMedia;
use App\Enums\UsageFeature;
use App\Models\Interaction;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Replaces the `[áudio]` marker on an Interaction with what was actually said.
 *
 * This runs off the webhook rather than inside it: Meta wants its 200 within a
 * few seconds and redelivers anything slower, and a download plus a
 * transcription does not fit in that budget.
 *
 * The reason it is worth doing at all is `content`. Every analysis in the app —
 * the conversation insight, the scan, the recommendation — builds its prompt
 * from `Interaction::content`, so without this job all three would read the
 * literal string `[áudio]` and be blind to precisely the messages that carry
 * the most tone. Writing the transcript into that same column is the whole
 * integration; none of those services knows a message was spoken.
 *
 * The organization travels in the payload, as it must: `handle` runs with no
 * request, `SetCurrentOrganization` never ran, and `interactions` is under RLS.
 * Without the tenant the `find()` returns null exactly as if the row had been
 * deleted, and the `update()` matches nothing while reporting success.
 *
 * Both channels feed it — the webhook and the direct connection — and only the download
 * differs, which is `FetchInteractionMedia`'s; everything after the bytes is
 * one path.
 *
 * The access token deliberately does **not** travel with it. A queue payload
 * sits readable in Redis for as long as the job lives (longer, if it fails);
 * the token is re-read from the account inside the tenant instead.
 */
class TranscribeWhatsAppAudio implements ShouldQueue
{
    use Queueable;

    /**
     * Comfortably above a download plus a transcription, and still under every
     * connection's `retry_after` of 300 — see the queue notes in the README.
     */
    public int $timeout = 180;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $interactionId,
    ) {}

    public function handle(FetchInteractionMedia $fetch, TranscribeAudio $transcribe): void
    {
        Tenancy::runFor($this->organizationId, fn () => $this->transcribe($fetch, $transcribe));
    }

    private function transcribe(FetchInteractionMedia $fetch, TranscribeAudio $transcribe): void
    {
        $interaction = Interaction::find($this->interactionId);

        if (! $interaction) {
            // The customer — and with them the conversation — was removed
            // between the webhook and the worker.
            return;
        }

        if (filled($interaction->metadata['revoked_at'] ?? null)) {
            // Its sender deleted it for everyone (the direct connection): there is no file
            // to keep and nothing to transcribe.
            return;
        }

        $this->recordStatus($interaction, 'processing');

        // From whichever channel received it — the webhook or the direct connection.
        $media = $fetch->handle($interaction);

        if (! $media) {
            // Nothing to fetch, or nothing to fetch it with (see
            // FetchInteractionMedia). Not a failure to retry — the marker
            // simply stays.
            $this->recordStatus($interaction, 'skipped');

            return;
        }

        try {
            // Nobody asked: the line's owner, whose conversation it is.
            $text = Measured::as(UsageFeature::Transcription, fn () => $transcribe->handle($media->path, $media->mimeType), owner: $interaction->user_id);
        } finally {
            $media->discard();
        }

        // Read: the direct connection may drop the file's keys now. A retry after this point
        // has the transcript's write left to do, not the download.
        $fetch->release($interaction);

        if (blank($text)) {
            // Silence, background noise, a misfired recording. Overwriting the
            // marker with an empty string would leave a blank line in the
            // timeline and an empty turn in every prompt.
            $this->recordStatus($interaction, 'empty');

            return;
        }

        $interaction->update([
            'content' => $text,
            'metadata' => [
                ...$interaction->metadata ?? [],
                'transcription' => [
                    'status' => 'done',
                    'model' => config('services.transcription.provider').'/'.config('services.transcription.model'),
                    'at' => now()->toIso8601String(),
                ],
            ],
        ]);

        // No conversation-insight re-read is queued here on purpose.
        // RecordWhatsAppEvent already opened one for this customer when the
        // message arrived, and that read is debounced by 20 minutes — an
        // interval this job clears by orders of magnitude, retries included.
        // By the time it runs, `content` is the transcript. Queueing again
        // would only touch the pending row and push it further out.
    }

    private function recordStatus(Interaction $interaction, string $status): void
    {
        $interaction->update([
            'metadata' => [
                ...$interaction->metadata ?? [],
                'transcription' => [
                    ...$interaction->metadata['transcription'] ?? [],
                    'status' => $status,
                ],
            ],
        ]);
    }

    /**
     * The tenant matters here for the same reason it does in handle(): marking
     * the attempt as failed is an UPDATE, and RLS filters it identically. With
     * no organization it matches zero rows and reports success, leaving the
     * interaction stuck on `processing` with nothing in the log.
     */
    public function failed(Throwable $exception): void
    {
        Tenancy::runFor($this->organizationId, function () {
            $interaction = Interaction::find($this->interactionId);

            if ($interaction) {
                $this->recordStatus($interaction, 'failed');
            }
        });
    }
}
