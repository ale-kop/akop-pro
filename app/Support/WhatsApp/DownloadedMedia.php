<?php

namespace App\Support\WhatsApp;

/**
 * An attachment already on our disk: where the bytes landed, and what Meta says
 * they are.
 *
 * The path is a temporary file and belongs to whoever asked for the download —
 * `DownloadWhatsAppMedia` never deletes it, because the caller is the only one
 * who knows when it has finished reading it. Call `discard()` in a `finally`.
 */
class DownloadedMedia
{
    public function __construct(
        public readonly string $path,
        public readonly ?string $mimeType,
    ) {}

    public function discard(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
