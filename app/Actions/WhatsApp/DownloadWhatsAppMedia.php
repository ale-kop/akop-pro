<?php

namespace App\Actions\WhatsApp;

use App\Support\WhatsApp\DownloadedMedia;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Brings an attachment's bytes down from Meta, in the two hops the Cloud API
 * requires.
 *
 * The webhook only ever carries a `media_id`. Resolving it — `GET /{media-id}`
 * on the Graph host — answers with a **signed** URL on a separate CDN
 * (`lookaside.fbsbx.com`), which is why the second hop cannot go through the
 * `Http::whatsapp` macro: that macro's `baseUrl` points at Graph, and prefixing
 * an absolute URL with it would produce nonsense. Both hops still need the
 * WABA's bearer token; the CDN refuses an anonymous request the same way Graph
 * does.
 *
 * Two clocks make this a single, uninterrupted operation rather than something
 * to split across jobs: the signed URL lasts **5 minutes**, and the `media_id`
 * from a webhook stops resolving after **7 days**. Persisting either one buys
 * nothing — by the time anything would read it back, it is already dead.
 */
class DownloadWhatsAppMedia
{
    /**
     * The Laravel HTTP client sends no User-Agent at all, and there are
     * repeated reports of the CDN answering oddly to a request without one.
     * Not something Meta documents, so this is precaution rather than a fix for
     * a diagnosed failure — it costs one header and removes a variable.
     */
    private const USER_AGENT = 'AKOP-Pro/1.0';

    public function handle(string $mediaId, string $token): DownloadedMedia
    {
        [$url, $mimeType] = $this->resolve($mediaId, $token);

        $response = Http::withToken($token)
            ->withHeaders(['User-Agent' => self::USER_AGENT])
            ->connectTimeout(5)
            ->timeout(60)
            ->get($url);

        if (! $response->successful()) {
            throw new RuntimeException(
                "Download of WhatsApp media [{$mediaId}] failed with status {$response->status()}."
            );
        }

        // tempnam() creates the file, so nothing else can claim the name in
        // between — and the caller can always call discard() on the result,
        // including when the write below fails halfway through.
        $path = tempnam(sys_get_temp_dir(), 'wa-media-');

        if ($path === false) {
            throw new RuntimeException('Could not create a temporary file for the WhatsApp media.');
        }

        file_put_contents($path, $response->body());

        return new DownloadedMedia($path, $mimeType);
    }

    /**
     * @return array{0: string, 1: string|null} The signed URL and Meta's own mime type.
     */
    private function resolve(string $mediaId, string $token): array
    {
        $response = Http::whatsapp($token)->get("/{$mediaId}");

        if (! $response->successful()) {
            throw new RuntimeException(
                "WhatsApp media [{$mediaId}] could not be resolved: status {$response->status()}."
            );
        }

        $url = $response->json('url');

        if (blank($url)) {
            // A 200 with no url is what an id that aged past Meta's 7-day
            // window looks like. Retrying will not bring it back, but failing
            // loudly is still right: the alternative is a job that reports
            // success and leaves the interaction untranscribed forever.
            throw new RuntimeException("WhatsApp media [{$mediaId}] came back with no download URL.");
        }

        return [$url, $response->json('mime_type')];
    }
}
