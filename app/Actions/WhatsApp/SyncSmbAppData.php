<?php

namespace App\Actions\WhatsApp;

use App\Exceptions\WhatsAppApiException;
use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\Http;

/**
 * Asks Meta for the data that already existed in the WhatsApp Business app when
 * the number was connected through Coexistence.
 *
 * These are two independent calls: `smb_app_state_sync` brings the address
 * book's contacts and `history`, the previous conversations. Meta answers
 * immediately and delivers the content later, through the webhook — the matching
 * fields land in RecordWhatsAppEvent like any other event.
 *
 * The window is 24h from the onboarding: once it passes, the customer has to be
 * disconnected and reconnected from scratch.
 */
class SyncSmbAppData
{
    /**
     * `$includeHistory` is the decision of the organization that owns the number
     * (`organizations.import_whatsapp_history`), resolved by the caller. The
     * default is `false` on purpose: if someone forgets to pass it, the error is
     * failing to import — recoverable by reconnecting within the 24h — and not
     * pulling in a data subject's conversation nobody authorized, which cannot be
     * undone.
     */
    public function handle(WhatsappAccount $account, string $phoneNumberId, bool $includeHistory = false): void
    {
        $this->request($account, $phoneNumberId, 'smb_app_state_sync');

        // Only the history is optional. Contacts are the minimum for the
        // conversation to arrive with a name instead of a number, and they carry
        // no message content — the LGPD decision is about the other one.
        if ($includeHistory) {
            $this->request($account, $phoneNumberId, 'history');
        }
    }

    private function request(WhatsappAccount $account, string $phoneNumberId, string $syncType): void
    {
        $response = Http::whatsapp($account->access_token)
            ->post("/{$phoneNumberId}/smb_app_data", [
                'messaging_product' => 'whatsapp',
                'sync_type' => $syncType,
            ]);

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }
    }
}
