<?php

namespace App\Http\Controllers;

use App\Models\Media;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * MediaLibrary's only way out.
 *
 * The `media` disk is private and has no link in `public/`, so no file is
 * reachable by a direct URL: everything comes through here, authenticated and
 * authorized.
 */
class MediaController extends Controller
{
    public function show(Media $media, string $conversion = ''): StreamedResponse
    {
        $this->authorize('view', $media);

        // Already-generated conversions only — the name comes from the URL, and
        // passing it along unchecked would leave part of the file path in the
        // caller's hands. The original is the `''` case.
        abort_if($conversion !== '' && ! $media->hasGeneratedConversion($conversion), 404);

        $disk = Storage::disk($conversion === '' ? $media->disk : ($media->conversions_disk ?? $media->disk));
        $path = $conversion === ''
            ? $media->getPathRelativeToRoot()
            : $media->getPathRelativeToRoot($conversion);

        abort_unless($disk->exists($path), 404);

        $headers = [
            // Every link the app draws carries the file's uuid
            // (`Media::showUrl()`), so each URL points forever at the same
            // bytes and a long cache is safe — and `private` keeps the file out
            // of any shared cache along the way.
            'Cache-Control' => 'private, max-age=31536000, immutable',

            // Serve the type we recorded and nothing else. Without this a
            // browser is free to sniff the bytes and decide a file we stored as
            // a document is really HTML — and act on it, on our own origin.
            'X-Content-Type-Options' => 'nosniff',
        ];

        // Only what a page actually renders in place is served inline: avatars
        // and the photos on a customer's timeline. Everything else downloads.
        //
        // This is not about convenience. Since WhatsApp attachments landed, the
        // files behind this route include documents a stranger sent to a
        // salesperson's number, and an inline response is what turns "we kept
        // your customer's file" into script running on the app's domain.
        // `StoreWhatsAppAttachment` already refuses anything outside an
        // allowlist; this is the second lock, on the way out.
        return str_starts_with((string) $media->mime_type, 'image/')
            ? $disk->response($path, $media->file_name, $headers)
            : $disk->download($path, $media->file_name, $headers);
    }
}
