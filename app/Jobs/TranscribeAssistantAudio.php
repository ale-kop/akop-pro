<?php

namespace App\Jobs;

use App\Actions\Media\TranscribeAudio;
use App\Actions\WhatsApp\DownloadWhatsAppMedia;
use App\Models\AssistantMessage;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Turns a voice note sent to AKOP Pro's own number into the words it carried,
 * then lets the ordinary command channel answer them.
 *
 * A salesperson between calls has one hand free at best, and the assistant used
 * to tell them so: anything that was not text got "só entendo texto". This is
 * the missing half of that sentence — the transcript is written into
 * `AssistantMessage::content` and `HandleAssistantCommand` is dispatched over
 * it, so **an audio command goes down exactly the same ladder a typed one
 * does.** Nothing downstream knows the difference, which is why "briefing do
 * João" and "liguei pro João, ele quer a proposta sexta" both work spoken
 * without either being implemented twice.
 *
 * A job of its own rather than a step inside `HandleAssistantCommand`, for the
 * same reason that job is not part of the webhook: a download plus a
 * transcription does not fit in a 60-second budget, and it must not be replayed
 * by a retry of something else. One reply still reaches the salesperson —
 * there is no "estou ouvindo…" first, which would be a second billed message
 * saying nothing.
 *
 * The token is `services.whatsapp.assistant.token`, AKOP's own, so unlike
 * `TranscribeWhatsAppAudio` there is no WABA to look up: the message came in on
 * our number by definition. The tenant still travels in the payload, because
 * `assistant_messages` is under RLS and a worker has no request — without it
 * the `find()` returns null exactly as if the row had been deleted.
 */
class TranscribeAssistantAudio implements ShouldQueue
{
    use Queueable;

    /**
     * Comfortably above a download plus a transcription, and matching
     * `TranscribeWhatsAppAudio` — which is what keeps this off the list of
     * things that would force `retry_after` or supervisor's `stopwaitsecs` to
     * move (see the queue notes in the README).
     */
    public int $timeout = 180;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $assistantMessageId,
    ) {}

    public function handle(DownloadWhatsAppMedia $download, TranscribeAudio $transcribe): void
    {
        Tenancy::runFor($this->organizationId, fn () => $this->read($download, $transcribe));
    }

    /**
     * Answering anyway is the whole of this hook.
     *
     * Silence from a bot reads as broken, and the person is holding a phone
     * having just spoken into it. `HandleAssistantCommand` finds a message with
     * no words and says it could not make them out — which is true, and is a
     * better last word than nothing.
     *
     * The tenant is here for the ordinary reason: the update below is filtered
     * by the policy exactly like every other write.
     */
    public function failed(Throwable $exception): void
    {
        Tenancy::runFor($this->organizationId, function () {
            $inbound = AssistantMessage::find($this->assistantMessageId);

            if ($inbound && $inbound->status === 'pending') {
                $this->finish($inbound, 'failed');
            }
        });
    }

    private function read(DownloadWhatsAppMedia $download, TranscribeAudio $transcribe): void
    {
        // Explicit eager load is not needed here — nothing touches a relation —
        // but the status is: a retry arriving after the command was already
        // answered must not answer it a second time.
        $inbound = AssistantMessage::find($this->assistantMessageId);

        if (! $inbound || $inbound->status !== 'pending') {
            return;
        }

        $mediaId = $inbound->metadata['media']['id'] ?? null;
        $token = config('services.whatsapp.assistant.token');

        if (blank($mediaId) || blank($token)) {
            // Nothing to fetch, or nothing to fetch it with. Not a failure to
            // retry three times — but still a message somebody sent, so it is
            // handed on to be answered rather than dropped.
            $this->finish($inbound, 'skipped');

            return;
        }

        $this->status($inbound, 'processing');

        $media = $download->handle($mediaId, $token);

        try {
            // The mime type comes from Meta's own resolve rather than from the
            // webhook payload, and `TranscribeAudio` strips the `; codecs=opus`
            // parameter that would otherwise send an Ogg file up named .mp3.
            // The seller who sent the voice note asked for it.
            $text = Measured::by($inbound->user_id, fn () => $transcribe->handle($media->path, $media->mimeType));
        } finally {
            $media->discard();
        }

        blank($text)
            ? $this->finish($inbound, 'empty')
            : $this->finish($inbound, 'done', $text);
    }

    /**
     * Writes what was heard and hands the message to the command channel.
     *
     * `content` is the seam: from here on this is a message with words in it,
     * indistinguishable from a typed one to everything downstream. On silence
     * or a failure it stays empty, and that emptiness is what
     * `HandleAssistantCommand` reads to say it could not make the audio out.
     */
    private function finish(AssistantMessage $inbound, string $status, string $text = ''): void
    {
        $this->status($inbound, $status, filled($text) ? $text : null);

        HandleAssistantCommand::dispatch($this->organizationId, $inbound->id);
    }

    private function status(AssistantMessage $inbound, string $status, ?string $text = null): void
    {
        $inbound->update([
            ...($text !== null ? ['content' => $text] : []),
            'metadata' => [
                ...$inbound->metadata ?? [],
                'transcription' => [
                    ...$inbound->metadata['transcription'] ?? [],
                    'status' => $status,
                    'model' => config('services.transcription.provider').'/'.config('services.transcription.model'),
                ],
            ],
        ]);
    }
}
