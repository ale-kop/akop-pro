<?php

namespace App\Console\Commands;

use App\Exceptions\WhatsAppApiException;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * Reports — and, asked to, creates — the webhook subscription for AKOP Pro's
 * own WABA.
 *
 * A customer's WABA subscribes itself: `ConnectWhatsappAccount` POSTs to
 * `/subscribed_apps` as the last step of Embedded Signup. Ours never goes
 * through that flow, because we do not onboard ourselves through our own
 * popup — so this is the one subscription nobody makes automatically.
 *
 * The failure it prevents has no symptom on our side at all. Meta simply
 * delivers nothing: commands vanish before reaching the webhook, delivery
 * receipts never arrive, and the app looks like a salesperson who has stopped
 * writing. There is nothing in the log because there is no request.
 */
class AssistantWebhook extends Command
{
    protected $signature = 'assistant:webhook
                            {--subscribe : Subscribe the app to the WABA, instead of only reporting}';

    protected $description = "Reports (or creates) the webhook subscription on AKOP Pro's own WABA";

    public function handle(): int
    {
        $wabaId = config('services.whatsapp.assistant.waba_id');
        $token = config('services.whatsapp.assistant.token');

        if (blank($wabaId) || blank($token)) {
            $this->error('services.whatsapp.assistant is not configured (waba_id/token).');

            return self::FAILURE;
        }

        $this->line("WABA: {$wabaId}");

        if ($this->option('subscribe')) {
            return $this->subscribe($wabaId, $token);
        }

        return $this->report($wabaId, $token);
    }

    private function report(string $wabaId, string $token): int
    {
        $apps = $this->subscribedApps($wabaId, $token);

        if ($apps->isEmpty()) {
            $this->warn('  Nenhum app assinado — a Meta não entrega nada deste número.');
            $this->line('  Rode: php artisan assistant:webhook --subscribe');

            // Fails so the state shows up in monitoring rather than only on
            // whoever happened to run the command.
            return self::FAILURE;
        }

        $apps->each(fn (array $app) => $this->info(
            '  '.($app['whatsapp_business_api_data']['name'] ?? 'app desconhecido').
            ' ('.($app['whatsapp_business_api_data']['id'] ?? '?').')',
        ));

        // Subscribed to *something* is not subscribed to *us*: a sandbox WABA
        // arrives subscribed to Meta's own DevX app, which delivers nowhere
        // near this application.
        $ours = (string) config('services.whatsapp.app_id');

        if (filled($ours) && ! $apps->contains(fn (array $app) => ($app['whatsapp_business_api_data']['id'] ?? null) === $ours)) {
            $this->warn("  Nenhum deles é o app do AKOP Pro ({$ours}).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function subscribe(string $wabaId, string $token): int
    {
        $endpoint = "/{$wabaId}/subscribed_apps";

        $response = Http::whatsapp($token)->post($endpoint);

        if ($response->failed()) {
            $this->error('  '.WhatsAppApiException::fromResponse($response)->getMessage());

            return self::FAILURE;
        }

        $this->info('  Assinado. A Meta passa a entregar em '.route('whatsapp.webhook.receive'));

        // Read it back rather than trust the 200: the call is idempotent and
        // answers `success: true` either way, so the listing is the only proof
        // the subscription is actually there.
        return $this->report($wabaId, $token);
    }

    private function subscribedApps(string $wabaId, string $token): Collection
    {
        $response = Http::whatsapp($token)->get("/{$wabaId}/subscribed_apps");

        if ($response->failed()) {
            $this->error('  '.WhatsAppApiException::fromResponse($response)->getMessage());

            return collect();
        }

        return collect($response->json('data', []));
    }
}
