<?php

namespace App\Actions\WhatsApp;

use App\Exceptions\WhatsAppApiException;
use App\Support\WhatsApp\ActivityLog;
use Illuminate\Support\Facades\Http;

/**
 * Rewrites the body of a template Meta already has.
 *
 * Creating a second template under one name is refused, which is what makes
 * `AssistantNotice::body()` able to drift from what the WABA actually sends —
 * but editing is not: `POST /{template_id}` replaces the components and puts
 * the template back into review. The old wording keeps going out until the new
 * one is approved, so nothing breaks while it waits.
 *
 * **Name and language are immutable and are deliberately not sent.** Meta
 * rejects an edit that includes them, and the rejection reads as a generic
 * parameter error rather than as "you may not change that" — the same class of
 * hours-later confusion `SendWhatsAppTemplate::sanitize()` exists to avoid.
 *
 * Meta caps edits per template per month. That is not enforced here: the limit
 * is Meta's to state, it moves, and a guess encoded on this side would refuse a
 * legitimate edit with a number nobody could check.
 */
class UpdateMessageTemplate
{
    /**
     * @param  array{body: string, example?: string, button?: ?array{text: string, url: string, example: string}}  $data
     * @return array<string, mixed>
     */
    public function handle(string $templateId, array $data, ?string $token = null): array
    {
        $body = ['type' => 'BODY', 'text' => $data['body']];

        // Same rule as creation: a body carrying {{1}} without an example is
        // rejected, and an edit is a fresh review that applies it again.
        if (! empty($data['example'])) {
            $body['example'] = ['body_text' => [explode('|', $data['example'])]];
        }

        // Meta replaces every component with the ones sent, so a button left
        // out of an edit is a button removed.
        $payload = ['components' => array_values(array_filter([
            $body,
            empty($data['button']) ? null : self::buttons($data['button']),
        ]))];

        $endpoint = "/{$templateId}";

        $response = Http::whatsapp($token)->post($endpoint, $payload);

        ActivityLog::record(
            'Editar modelo de mensagem',
            "POST {$endpoint}",
            $payload,
            $response->json() ?? [],
            $response->successful(),
        );

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json() ?? [];
    }

    /**
     * A URL button as Meta wants it submitted, for a new template and an edit.
     *
     * @param  array{text: string, url: string, example: string}  $button
     * @return array<string, mixed>
     */
    public static function buttons(array $button): array
    {
        return ['type' => 'BUTTONS', 'buttons' => [[
            'type' => 'URL',
            'text' => $button['text'],
            'url' => $button['url'],
            'example' => [$button['example']],
        ]]];
    }
}
