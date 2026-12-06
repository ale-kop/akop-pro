<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates Meta's webhook X-Hub-Signature-256: HMAC-SHA256 of the raw body
 * using the app secret. Without it anyone can post fake events to the endpoint,
 * which is public by nature.
 */
class VerifyWhatsAppWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('services.whatsapp.app_secret');
        $header = $request->header('X-Hub-Signature-256');

        if (blank($secret) || blank($header)) {
            abort(403, 'Assinatura ausente.');
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, $header)) {
            abort(403, 'Assinatura inválida.');
        }

        return $next($request);
    }
}
