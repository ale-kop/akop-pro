<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Services\Assistant\IntentClassifier;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Enums\Lab;
use Tests\TestCase;

/**
 * What reaches the provider, read off the wire rather than off the agent.
 *
 * `laravel/ai` has no effort option, so `TunedAgent` puts `output_config` in
 * the body through `HasProviderOptions`. Nothing would fail if that hook
 * stopped being called: the model would run at its default — `medium` on Haiku
 * 5.5, a level up, billed as output — and every answer would still come back.
 * The only way to see it is the request itself, so this fakes HTTP instead of
 * the agent: a faked agent never builds a request at all.
 */
class ModelEffortTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.providers.anthropic.key' => 'test-key',
            'services.assistant.provider' => 'anthropic',
            'services.assistant.model' => 'claude-haiku-5-5',
            'services.assistant.effort' => 'low',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'id' => 'msg_test',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-haiku-5-5',
                'content' => [
                    // An empty thinking block first, the way Haiku 5.5 answers by
                    // default, so the classifier is also shown reading past it.
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
                    ['type' => 'text', 'text' => '{"intent": "resumo", "customer_name": "marcos", "payload": null, "kind": null}'],
                ],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 2900, 'output_tokens' => 40],
            ]),
        ]);
    }

    public function test_the_classifier_asks_for_the_configured_effort(): void
    {
        $understanding = app(IntentClassifier::class)->classify('o que eu já falei com o marcos');

        Http::assertSent(fn (Request $request): bool => $request['model'] === 'claude-haiku-5-5'
            && ($request['output_config']['effort'] ?? null) === 'low');

        // Read through the thinking block, not stopped by it.
        $this->assertSame('marcos', $understanding->customerName);
    }

    public function test_no_effort_configured_sends_no_output_config(): void
    {
        config(['services.assistant.effort' => null]);

        app(IntentClassifier::class)->classify('o que eu já falei com o marcos');

        Http::assertSent(fn (Request $request): bool => ! isset($request['output_config']));
    }

    /**
     * `*_AI_PROVIDER=openai` is a supported setting, and `output_config` is
     * Anthropic's word, not OpenAI's.
     */
    public function test_only_anthropic_is_told_the_effort(): void
    {
        $agent = new TunedAgent(instructions: 'x', effort: 'low');

        $this->assertSame(['output_config' => ['effort' => 'low']], $agent->providerOptions(Lab::Anthropic));
        $this->assertSame([], $agent->providerOptions(Lab::OpenAI));
        $this->assertSame([], $agent->providerOptions('openai'));
    }
}
