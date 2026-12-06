<?php

namespace App\Http\Controllers\WhatsApp;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Cloud API webhook. The GET is the verification Meta performs when registering
 * the URL; the POST receives the events (messages, statuses and the Coexistence
 * fields).
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $token = config('services.whatsapp.webhook_verify_token');

        abort_if(blank($token), 500, 'WHATSAPP_WEBHOOK_VERIFY_TOKEN não configurado.');

        // Meta sends hub.mode / hub.verify_token / hub.challenge — PHP replaces
        // the dot with an underscore when building the query string.
        abort_unless(
            $request->query('hub_mode') === 'subscribe'
                && hash_equals($token, (string) $request->query('hub_verify_token')),
            403,
        );

        // Meta requires the challenge returned as plain text.
        return response($request->query('hub_challenge'), 200)
            ->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): Response
    {
        ProcessWhatsAppWebhook::dispatch($request->all());

        return response('', 200);
    }
}
