<?php

namespace App\Actions\WhatsApp;

use App\Events\WhatsAppMessageSent;
use App\Exceptions\WhatsAppApiException;
use App\Support\WhatsApp\ActivityLog;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Sends an approved template through AKOP Pro's own number.
 *
 * The sibling of `SendWhatsAppMessage`, and the split is not stylistic: Meta
 * only accepts free-form text within 24 hours of the recipient's last inbound
 * message. Every proactive notice this app sends — a digest at 08:00, an alert
 * about a message that failed overnight — is by definition outside that window,
 * so it has to be a template or it does not go out at all.
 *
 * It deliberately does **not** call `RecordOutboundMessage`. These messages go
 * to a *salesperson*, not to a lead: recording one would open a customer whose
 * phone is the salesperson's own, which is the same reasoning
 * `SendWhatsAppMessage::from()` already spells out.
 */
class SendWhatsAppTemplate
{
    /**
     * @param  array<int, string>  $parameters  fills {{1}}, {{2}}… in the template body, in order
     * @param  ?string  $urlSuffix  the end of the URL button's address. Digits only: nothing says how Meta encodes anything else in it
     * @return array<string, mixed>
     */
    public function handle(
        string $to,
        string $template,
        array $parameters = [],
        string $language = 'pt_BR',
        ?string $urlSuffix = null,
    ): array {
        $parameters = array_map($this->sanitize(...), array_values($parameters));

        if ($urlSuffix !== null && ! ctype_digit($urlSuffix)) {
            throw new InvalidArgumentException("A template's URL suffix must be digits. Got: {$urlSuffix}");
        }

        $components = array_values(array_filter([
            $parameters === [] ? null : [
                'type' => 'body',
                'parameters' => array_map(
                    fn (string $value) => ['type' => 'text', 'text' => $value],
                    $parameters,
                ),
            ],
            $urlSuffix === null ? null : [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => [['type' => 'text', 'text' => $urlSuffix]],
            ],
        ]));

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => PhoneNumber::normalize($to),
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $language],
                ...($components === [] ? [] : ['components' => $components]),
            ],
        ];

        $endpoint = '/'.config('services.whatsapp.assistant.phone_number_id').'/messages';

        $response = Http::whatsapp(config('services.whatsapp.assistant.token'))->post($endpoint, $payload);

        ActivityLog::record(
            'Enviar modelo de mensagem',
            "POST {$endpoint}",
            $payload,
            $response->json() ?? [],
            $response->successful(),
        );

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        $result = $response->json() ?? [];

        // A template is the one thing here that costs money today — the 24h
        // window does not cover it, which is the whole reason this class is
        // separate from `SendWhatsAppMessage`. Fired after the failure check:
        // a refused send is not billed.
        event(new WhatsAppMessageSent(
            $result['messages'][0]['id'] ?? null,
            config('services.whatsapp.assistant.phone_number_id'),
        ));

        return $result;
    }

    /**
     * Meta refuses a body parameter carrying a newline, a tab or four or more
     * consecutive spaces (errors 132000/131008), and the refusal arrives as a
     * generic "parameter format mismatch" hours after anybody was watching.
     *
     * Failing here instead is the difference between a stack trace naming the
     * offending value and a digest that quietly stops going out at 08:00. It is
     * also why a digest is several short parameters rather than one pre-built
     * multi-line block — the formatting has to live in the approved template,
     * not in what we substitute into it.
     */
    private function sanitize(mixed $value): string
    {
        $value = (string) $value;

        if (preg_match('/[\r\n\t]|\x20{4,}/', $value)) {
            throw new InvalidArgumentException(
                'A WhatsApp template parameter cannot contain a line break, a tab or 4+ consecutive spaces. Got: '.$value,
            );
        }

        return $value;
    }
}
