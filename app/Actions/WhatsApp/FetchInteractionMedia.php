<?php

namespace App\Actions\WhatsApp;

use App\Models\Interaction;
use App\Models\WhatsappNumber;
use App\Support\LinkedDevice\Sidecar;
use App\Support\WhatsApp\DownloadedMedia;
use RuntimeException;

/**
 * The file a WhatsApp interaction carried, on our disk, from whichever channel
 * received it — the download half of `TranscribeWhatsAppAudio` and
 * `StoreWhatsAppAttachment`, split from what they do with the bytes so both
 * channels go through one transcription and one attachment rule.
 *
 * - **The webhook** (Coexistence): the media id and the WABA's token, through
 *   `DownloadWhatsAppMedia`'s two hops.
 * - **The direct connection** (`metadata.source = linked_device`): the sidecar downloads and
 *   decrypts, and answers the bytes. The media keys never leave it; Laravel
 *   holds only the row's `media.ref`.
 *
 * Null means there is nothing to fetch, which is not a failure to retry: no
 * media id or no live token, or a file the direct connection no longer has keys for or the
 * host no longer has. The marker simply stays.
 */
class FetchInteractionMedia
{
    public function __construct(
        private readonly DownloadWhatsAppMedia $download,
        private readonly Sidecar $sidecar,
    ) {}

    public function handle(Interaction $interaction): ?DownloadedMedia
    {
        if ($this->isLinkedDevice($interaction)) {
            return $this->fromSidecar($interaction);
        }

        $mediaId = $interaction->metadata['media']['id'] ?? null;
        $token = $this->accessToken($interaction);

        // The number was unassigned, or the WABA disconnected before the
        // worker got here.
        if (blank($mediaId) || blank($token)) {
            return null;
        }

        return $this->download->handle($mediaId, $token);
    }

    /**
     * The file is processed: the direct connection may drop its keys now rather than when
     * they expire. Never raises — the keys expire on their own anyway.
     */
    public function release(Interaction $interaction): void
    {
        if ($this->isLinkedDevice($interaction) && ($ref = $interaction->metadata['media']['ref'] ?? null)) {
            rescue(fn () => $this->sidecar->forgetMedia((int) $interaction->metadata['linked_device_id'], (int) $ref));
        }
    }

    private function isLinkedDevice(Interaction $interaction): bool
    {
        return ($interaction->metadata['source'] ?? null) === Interaction::SOURCE_LINKED_DEVICE;
    }

    private function fromSidecar(Interaction $interaction): ?DownloadedMedia
    {
        $deviceId = $interaction->metadata['linked_device_id'] ?? null;
        $ref = $interaction->metadata['media']['ref'] ?? null;

        if (blank($deviceId) || blank($ref)) {
            return null;
        }

        $file = $this->sidecar->media((int) $deviceId, (int) $ref);
        if ($file === null) {
            return null;
        }

        $bytes = base64_decode((string) $file['data'], true);
        if ($bytes === false) {
            throw new RuntimeException("The direct connection answered undecodable media for interaction {$interaction->id}.");
        }

        // Same contract as DownloadWhatsAppMedia: tempnam() claims the name,
        // and the caller discards the file when it is done reading it.
        $path = tempnam(sys_get_temp_dir(), 'wa-media-');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary file for the WhatsApp media.');
        }
        file_put_contents($path, $bytes);

        return new DownloadedMedia($path, $file['mime'] ?? $interaction->metadata['media']['mime'] ?? null);
    }

    /**
     * The token belongs to the WABA the message came through, reached from the
     * number stamped on the interaction. Explicit eager load: a single-row
     * fetch does not arm strict mode (see AGENTS.md).
     */
    private function accessToken(Interaction $interaction): ?string
    {
        $phoneNumberId = $interaction->metadata['wa_phone_number_id'] ?? null;

        if (blank($phoneNumberId)) {
            return null;
        }

        return WhatsappNumber::with('account')
            ->where('phone_number_id', $phoneNumberId)
            ->first()
            ?->account
            ?->access_token;
    }
}
