<?php

namespace App\Ai;

use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;

/**
 * The one agent every model call in the app is built from, carrying how hard
 * the model should think.
 *
 * `laravel/ai` has no first-class effort option. What `providerOptions()`
 * returns is merged into the request body, so this is how
 * `output_config.effort` reaches Anthropic. A null effort sends nothing, and
 * the model runs at its own default.
 *
 * Only Anthropic gets it: `*_AI_PROVIDER=openai` is a supported setting, and an
 * `output_config` sent to OpenAI is not.
 *
 * **Every call site uses this class, including the ones that set no effort.**
 * `laravel/ai` keys a fake by the agent's exact class, so a test that fakes
 * `TunedAgent` does not cover an `AnonymousAgent` built next to it — that one
 * goes out over HTTP. One class for every call keeps one fake covering all of
 * them. `ModelCallContractTest` refuses a bare `AnonymousAgent` under `app/`.
 */
class TunedAgent extends AnonymousAgent implements HasProviderOptions
{
    public function __construct(
        string $instructions,
        iterable $messages = [],
        iterable $tools = [],
        public readonly ?string $effort = null,
    ) {
        parent::__construct($instructions, $messages, $tools);
    }

    public function providerOptions(Lab|string $provider): array
    {
        if ($provider !== Lab::Anthropic || blank($this->effort)) {
            return [];
        }

        return ['output_config' => ['effort' => $this->effort]];
    }
}
