<?php

namespace Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The one webhook subscription nobody makes automatically.
 *
 * A customer's WABA subscribes itself during Embedded Signup; AKOP Pro's own
 * never goes through that flow. Missing, Meta delivers nothing at all — no
 * request, no error, no log line — so the command has to be loud about it.
 */
class AssistantWebhookCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.graph_url', 'https://graph.facebook.com');
        config()->set('services.whatsapp.graph_version', 'v23.0');
        config()->set('services.whatsapp.assistant.waba_id', 'AKOP-PRO-WABA');
        config()->set('services.whatsapp.assistant.token', 'assistant-token');
        config()->set('services.whatsapp.app_id', '100000000000001');

        Http::preventStrayRequests();
    }

    public function test_it_fails_when_nothing_is_subscribed(): void
    {
        Http::fake(['*/subscribed_apps' => Http::response(['data' => []])]);

        $this->artisan('assistant:webhook')
            ->expectsOutputToContain('Nenhum app assinado')
            ->assertExitCode(Command::FAILURE);
    }

    /**
     * A sandbox WABA arrives subscribed to Meta's own DevX app, which delivers
     * nowhere near this application. "Subscribed to something" is not the same
     * as "subscribed to us", and the difference is invisible from the app.
     */
    public function test_it_fails_when_subscribed_to_someone_elses_app(): void
    {
        Http::fake(['*/subscribed_apps' => Http::response(['data' => [[
            'whatsapp_business_api_data' => [
                'id' => '100000000000002',
                'name' => 'Another App',
            ],
        ]]])]);

        $this->artisan('assistant:webhook')
            ->expectsOutputToContain('Nenhum deles é o app do AKOP Pro')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_it_passes_when_our_app_is_subscribed(): void
    {
        Http::fake(['*/subscribed_apps' => Http::response(['data' => [[
            'whatsapp_business_api_data' => ['id' => '100000000000001', 'name' => 'AKOP Pro'],
        ]]])]);

        $this->artisan('assistant:webhook')->assertExitCode(Command::SUCCESS);
    }

    /**
     * The POST is idempotent and answers `success: true` whether or not it
     * changed anything, so the listing afterwards is the only real proof.
     */
    public function test_subscribing_posts_and_then_verifies(): void
    {
        Http::fakeSequence()
            ->push(['success' => true])
            ->push(['data' => [[
                'whatsapp_business_api_data' => ['id' => '100000000000001', 'name' => 'AKOP Pro'],
            ]]]);

        $this->artisan('assistant:webhook', ['--subscribe' => true])
            ->assertExitCode(Command::SUCCESS);

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), '/AKOP-PRO-WABA/subscribed_apps'));
    }

    public function test_it_refuses_to_run_unconfigured(): void
    {
        config()->set('services.whatsapp.assistant.waba_id', null);

        $this->artisan('assistant:webhook')->assertExitCode(Command::FAILURE);

        Http::assertNothingSent();
    }
}
