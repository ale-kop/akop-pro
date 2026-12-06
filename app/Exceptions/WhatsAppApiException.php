<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * An error returned by the Graph API. Self-contained: it reports with context
 * and renders Meta's message, which is what has to appear on screen while the
 * App Review evidence is being recorded.
 */
class WhatsAppApiException extends Exception
{
    public function __construct(
        string $message,
        private readonly array $error = [],
        private readonly int $status = 502,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error', []);

        $message = $error['error_user_msg']
            ?? $error['message']
            ?? 'A Graph API recusou a chamada.';

        return new self($message, $error, $response->status());
    }

    /**
     * Meta refused the token, not the call.
     *
     * Code 190 (`OAuthException`) covers an expired token, one revoked by the
     * customer and one invalidated by Meta — cases where `token_expires_at` does
     * not help, because the token's death has no date marked.
     */
    public function isInvalidToken(): bool
    {
        return (int) ($this->error['code'] ?? 0) === 190;
    }

    public function report(): void
    {
        Log::warning('WhatsApp Graph API error', [
            'status' => $this->status,
            'error' => $this->error,
        ]);
    }

    public function render(Request $request)
    {
        // Normal navigation, not AJAX: returning JSON would show the raw object
        // on screen.
        //
        // Sending to /whatsapp only helps when the failure came from another
        // route. If /whatsapp itself raised the error (expired token while
        // listing templates), redirecting to it means redirecting to the page
        // that just failed — the browser runs that until it cuts off with
        // ERR_TOO_MANY_REDIRECTS. In that case the exception bubbles up: the
        // screen handles Meta's error and still opens (see
        // WhatsAppDemoController::index).
        if (! $request->wantsJson() && ! $request->routeIs('whatsapp.demo.index')) {
            return redirect()
                ->route('whatsapp.demo.index')
                ->with('error', $this->getMessage());
        }

        if (! $request->wantsJson()) {
            return null;
        }

        return response()->json([
            'message' => $this->getMessage(),
            'title' => 'WhatsApp',
            'type' => 'error',
        ], $this->status >= 400 && $this->status < 600 ? $this->status : 502);
    }

    public function context(): array
    {
        return ['meta_error' => $this->error];
    }
}
