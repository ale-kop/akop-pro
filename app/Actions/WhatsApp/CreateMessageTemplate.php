<?php

namespace App\Actions\WhatsApp;

use App\Exceptions\WhatsAppApiException;
use App\Support\WhatsApp\ActivityLog;
use Illuminate\Support\Facades\Http;

/**
 * Creates a message template in the WABA.
 *
 * Evidence for the whatsapp_business_management permission: Meta asks for a
 * separate video, showing only the template creation.
 */
class CreateMessageTemplate
{
    public function handle(array $data, ?string $wabaId = null, ?string $token = null): array
    {
        $wabaId ??= config('services.whatsapp.waba_id');

        $components = [[
            'type' => 'BODY',
            'text' => $data['body'],
        ]];

        // Placeholders {{1}}, {{2}}... require examples, otherwise Meta rejects it.
        if ($examples = $this->exampleValues($data)) {
            $components[0]['example'] = ['body_text' => [$examples]];
        }

        if (! empty($data['footer'])) {
            $components[] = ['type' => 'FOOTER', 'text' => $data['footer']];
        }

        if (! empty($data['button'])) {
            $components[] = UpdateMessageTemplate::buttons($data['button']);
        }

        $payload = [
            'name' => $data['name'],
            'language' => $data['language'],
            'category' => $data['category'],
            'components' => $components,
        ];

        $endpoint = "/{$wabaId}/message_templates";

        $response = Http::whatsapp($token)->post($endpoint, $payload);

        ActivityLog::record(
            'Criar modelo de mensagem',
            "POST {$endpoint}",
            $payload,
            $response->json() ?? [],
            $response->successful(),
        );

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json();
    }

    /**
     * @return array<int, string>
     */
    private function exampleValues(array $data): array
    {
        preg_match_all('/\{\{(\d+)\}\}/', $data['body'], $matches);

        if (empty($matches[1])) {
            return [];
        }

        $provided = array_values(array_filter(
            array_map('trim', explode('|', $data['example'] ?? ''))
        ));

        $count = max(array_map('intval', $matches[1]));

        return collect(range(1, $count))
            ->map(fn (int $i) => $provided[$i - 1] ?? "exemplo {$i}")
            ->all();
    }
}
