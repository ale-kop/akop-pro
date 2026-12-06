<?php

namespace App\Jobs;

use App\Actions\Media\ExtractDocumentText;
use App\Actions\WhatsApp\FetchInteractionMedia;
use App\Models\Interaction;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps the photo or the document a WhatsApp message carried.
 *
 * Not so it can be read by anything — nothing here transcribes, describes or
 * summarises the file. The point is narrower and more useful: the proposal, the
 * contract, the price list and the photo of the part are what a salesperson
 * goes looking for months later, and until now the timeline said `[documento]`
 * and the bytes were gone.
 *
 * "Gone" is literal, and it is what forces this to run now rather than on
 * demand. `DownloadWhatsAppMedia` documents the two clocks: the signed CDN URL
 * lasts five minutes and the `media_id` from a webhook stops resolving after
 * seven days. There is no later.
 *
 * The webhook and the direct connection both feed it; `FetchInteractionMedia` is the one
 * part that differs, so the allowlist below and the sniffing hold for a file
 * from either.
 *
 * Same shape as `TranscribeWhatsAppAudio`, for the same reasons: it runs off
 * the webhook because Meta wants its 200 within seconds; the organization
 * travels in the payload because `handle` runs with no request and `media` is
 * under RLS — written with no tenant, `media.organization_id` is NULL and the
 * row is invisible to everyone, including the person who received it; and the
 * access token deliberately does *not* travel with it, because a queue payload
 * sits readable in Redis for as long as the job lives.
 */
class StoreWhatsAppAttachment implements ShouldQueue
{
    use Queueable;

    /**
     * A download and a disk write, comfortably under every connection's
     * `retry_after` of 300 — see the queue notes in the README.
     */
    public int $timeout = 120;

    public int $tries = 3;

    /**
     * What we are willing to put on our own disk and serve back from our own
     * origin.
     *
     * An allowlist rather than a blocklist, and sniffed from the bytes rather
     * than read from the webhook, because both halves matter. `mime_type` in
     * the payload is whatever the sender's phone claimed; and the file arrives
     * from a stranger who messaged a number, not from the account holder — the
     * asymmetry that makes this stricter than the avatar upload rule in
     * CLAUDE.md, which already refuses SVG for exactly this reason. SVG and
     * HTML are documents with script in them, and served from our domain they
     * are XSS on the app's own origin.
     */
    private const ALLOWED = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif',
        'application/pdf',
        'text/plain', 'text/csv',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /**
     * The types `ExtractDocumentText` can actually read.
     *
     * Narrower than what gets stored, and deliberately not that action's own
     * `default` branch — which falls back to `file_get_contents()` and assumes
     * text. Handed a photo or a spreadsheet it would write the raw bytes into
     * `custom_properties` as mangled UTF-8: megabytes of noise per row, in a
     * column every read of that media loads.
     *
     * No model is involved. This is a parser — the same one the CV upload has
     * used since it shipped.
     */
    private const TEXT_EXTRACTABLE = ['pdf', 'doc', 'docx', 'txt', 'csv'];

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $interactionId,
    ) {}

    public function handle(FetchInteractionMedia $fetch, ExtractDocumentText $extract): void
    {
        Tenancy::runFor($this->organizationId, fn () => $this->store($fetch, $extract));
    }

    private function store(FetchInteractionMedia $fetch, ExtractDocumentText $extract): void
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
            $mimeType = File::mimeType($media->path) ?: null;

            if (! in_array($mimeType, self::ALLOWED, true)) {
                // Recorded rather than thrown: a type we refuse is a normal
                // outcome of accepting files from strangers, not a fault to
                // retry three times. The timeline still shows the message.
                $this->recordStatus($interaction, 'rejected', $mimeType);
                $fetch->release($interaction);

                return;
            }

            $attachment = $interaction
                ->addMedia($media->path)
                ->usingName($this->attachmentTitle($interaction, $mimeType))
                ->usingFileName($this->fileName($interaction, $mimeType))
                ->toMediaCollection(Interaction::ATTACHMENTS);

            // Reading the document into plain text, so the file can be found by
            // what is inside it and not only by its name. `ExtractDocumentText`
            // already swallows and reports a file it cannot parse, writing an
            // empty string — a corrupt PDF must not cost us the file we just
            // managed to save.
            if (in_array(strtolower((string) $attachment->extension), self::TEXT_EXTRACTABLE, true)) {
                $extract->handle($attachment);
            }
        } finally {
            // addMedia() moves the file, so by here there is usually nothing
            // left — discard() is what covers the paths where there is.
            $media->discard();
        }

        $fetch->release($interaction);
        $this->recordStatus($interaction, 'done', $mimeType);
    }

    /**
     * What the timeline shows and what somebody searching will read.
     *
     * Named `attachmentTitle`, not `displayName`: `Illuminate\Queue\Queue`
     * probes every job for a public `displayName()` to label it in logs and
     * the failed-jobs table. `method_exists()` does not check visibility, so
     * a `private displayName()` here was found and then called from outside
     * the class — a fatal `Error`, thrown at dispatch time, before the job
     * ever reached a worker.
     */
    private function attachmentTitle(Interaction $interaction, ?string $mimeType): string
    {
        $sent = $interaction->attachmentName();

        return filled($sent)
            ? Str::limit(pathinfo($sent, PATHINFO_FILENAME), 120, '')
            : 'Imagem de '.$interaction->occurred_at?->format('d/m/Y H:i');
    }

    /**
     * The name the bytes are stored under.
     *
     * The sender's phone chose the original, which makes it hostile input: a
     * `../../` in there is a path, not a name. Only the basename survives, the
     * extension comes from the mime we sniffed rather than from anything
     * claimed, and MediaLibrary sanitises what is left — three passes, because
     * this is the one string in the flow that a stranger controls and that
     * touches the filesystem.
     */
    private function fileName(Interaction $interaction, ?string $mimeType): string
    {
        $sent = (string) $interaction->attachmentName();

        $base = Str::slug(pathinfo(basename($sent), PATHINFO_FILENAME)) ?: 'anexo';

        return Str::limit($base, 100, '').'.'.$this->extension($mimeType);
    }

    private function extension(?string $mimeType): string
    {
        return match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            'text/csv' => 'csv',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.ms-powerpoint' => 'ppt',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            default => 'bin',
        };
    }

    private function recordStatus(Interaction $interaction, string $status, ?string $mimeType = null): void
    {
        $interaction->update([
            'metadata' => [
                ...$interaction->metadata ?? [],
                'attachment' => array_filter([
                    'status' => $status,
                    // The type we actually found, which is the interesting one
                    // when the answer was "rejected".
                    'mime' => $mimeType,
                    'at' => now()->toIso8601String(),
                ]),
            ],
        ]);
    }

    /**
     * The salesperson was shown a message with a file on it. Leaving the status
     * on `processing` forever would be the timeline quietly lying about work
     * that has stopped.
     */
    public function failed(Throwable $exception): void
    {
        Tenancy::runFor($this->organizationId, function () {
            $interaction = Interaction::find($this->interactionId);

            $interaction && $this->recordStatus($interaction, 'failed');
        });
    }
}
