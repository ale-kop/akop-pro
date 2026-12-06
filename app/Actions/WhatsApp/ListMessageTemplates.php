<?php

namespace App\Actions\WhatsApp;

use App\Exceptions\WhatsAppApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * Lists the WABA's templates. In the App Review video it serves to show the
 * freshly created template already existing in the account, right after the
 * POST.
 */
class ListMessageTemplates
{
    public function handle(?string $wabaId = null, ?string $token = null): Collection
    {
        $wabaId ??= config('services.whatsapp.waba_id');

        if (blank($wabaId)) {
            return collect();
        }

        $response = Http::whatsapp($token)->get("/{$wabaId}/message_templates", [
            // `id` is what `UpdateMessageTemplate` posts to: an edit addresses
            // the template directly, not the WABA that holds it.
            'fields' => 'id,name,status,category,language,components',
            'limit' => 10,
        ]);

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return collect($response->json('data', []));
    }
}
