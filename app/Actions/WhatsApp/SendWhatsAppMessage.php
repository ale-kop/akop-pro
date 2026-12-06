<?php

namespace App\Actions\WhatsApp;

use App\Enums\UsageFeature;
use App\Events\WhatsAppMessageSent;
use App\Exceptions\WhatsAppApiException;
use App\Models\WhatsappNumber;
use App\Support\Usage\Measured;
use App\Support\WhatsApp\ActivityLog;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Http;

/**
 * Sends a text message through the Cloud API.
 *
 * Evidence for the whatsapp_business_messaging permission: the video shows AKOP
 * Pro firing this call and the same text arriving on WhatsApp.
 */
class SendWhatsAppMessage
{
    public function __construct(
        private readonly RecordOutboundMessage $record,
    ) {}

    /**
     * Sends through the salesperson's number — each has their own, and the token
     * is that of the WABA owning the number.
     */
    public function from(WhatsappNumber $number, string $to, string $body): array
    {
        $account = $number->relationLoaded('account') ? $number->account : $number->account()->first();

        // An expired token returns a generic 401 from Meta, which on screen
        // becomes "invalid session" and sends the salesperson looking for the
        // problem in the wrong place. What fixes it is reconnecting WhatsApp —
        // so say that.
        if ($account?->tokenExpired()) {
            throw $this->reconnectionNeeded();
        }

        try {
            // The organization's own WABA carries this one, so the cost is
            // theirs and not ours — which is the whole reason `payer` exists.
            // The line's owner pays for it when nobody signed in is sending.
            $result = Measured::as(UsageFeature::CustomerMessage, fn () => $this->handle(
                $to,
                $body,
                $number->phone_number_id,
                $account?->access_token,
            ), owner: $number->user_id);

            // Recorded here and not in handle(), because the timeline belongs to
            // conversations held through the customer's own connected number.
            // handle() also serves AKOP Pro's own number — the one that sends
            // the salesperson a nudge ("time to talk to Fulano") — and those
            // messages go to a *user*, not to a lead: recording them would open
            // a "customer" whose phone is the salesperson's own.
            $this->record->handle($to, $body, $result, $number->phone_number_id);

            return $result;
        } catch (WhatsAppApiException $e) {
            // The token can die before its date — revoked by the customer,
            // permission withdrawn, invalidated by Meta — and a system token has
            // no date at all. What finds out is this 190. Without recording it
            // here, the badge in /organization and the daily warning would keep
            // saying everything is fine while no message goes out.
            if (! $e->isInvalidToken()) {
                throw $e;
            }

            $account?->markTokenExpired();

            throw $this->reconnectionNeeded();
        }
    }

    /**
     * Meta returns a generic 401/190, which on screen becomes "invalid session"
     * and sends the salesperson looking for the problem in the wrong place. What
     * fixes it is reconnecting WhatsApp — so say that.
     */
    private function reconnectionNeeded(): WhatsAppApiException
    {
        return new WhatsAppApiException(
            'A conexão com o WhatsApp expirou. Reconecte o WhatsApp Business em /organization para voltar a enviar mensagens.',
            status: 409,
        );
    }

    public function handle(string $to, string $body, ?string $phoneNumberId = null, ?string $token = null): array
    {
        $phoneNumberId ??= config('services.whatsapp.phone_number_id');

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalize($to),
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];

        $endpoint = "/{$phoneNumberId}/messages";

        $response = Http::whatsapp($token)->post($endpoint, $payload);

        ActivityLog::record(
            'Enviar mensagem',
            "POST {$endpoint}",
            $payload,
            $response->json() ?? [],
            $response->successful(),
        );

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        $result = $response->json() ?? [];

        // After the failure check on purpose: a refused send costs nothing, and
        // metering it would report spend that never happened.
        event(new WhatsAppMessageSent($result['messages'][0]['id'] ?? null, $phoneNumberId));

        return $result;
    }

    /**
     * The Cloud API expects the number in E.164 with no "+" and no separators.
     */
    private function normalize(string $to): string
    {
        return PhoneNumber::normalize($to);
    }
}
