<?php

namespace Tests\Feature;

use App\Enums\AssistantIntent;
use App\Services\Assistant\IntentClassifier;
use ReflectionClass;
use Tests\TestCase;

/**
 * Holds the enum's Portuguese half against the prompt that teaches it.
 *
 * This tests the codebase rather than the product, like `TenancyContractTest`,
 * and for the same reason: the mistake it catches has no symptom of its own.
 * `AssistantIntent::promptToken()` and `IntentClassifier::INSTRUCTIONS` are two
 * hand-written lists of the same words, and when one drifts the intent simply
 * stops being reachable — the model answers a token nothing maps back, PHP
 * falls through to help, and every message meant for that intent is answered
 * with the menu. Forever, silently, with nothing raised anywhere.
 *
 * Both directions matter and they fail differently. A token in the enum that
 * the prompt never teaches is an intent the model cannot ask for; a token in
 * the prompt that the enum does not know is an answer PHP throws away.
 */
class AssistantIntentTest extends TestCase
{
    public function test_every_taught_token_is_named_in_the_classifiers_instructions(): void
    {
        $instructions = $this->instructions();

        foreach (AssistantIntent::cases() as $intent) {
            $token = $intent->promptToken();

            if ($token === null) {
                continue;
            }

            $this->assertStringContainsString(
                "- \"{$token}\":",
                $instructions,
                "The prompt does not teach \"{$token}\", so {$intent->name} can never be classified.",
            );
        }
    }

    public function test_every_token_the_prompt_teaches_maps_back_to_an_intent(): void
    {
        preg_match_all('/^- "([a-z_]+)":/m', $this->instructions(), $matches);

        $this->assertNotEmpty($matches[1], 'No intents were found in the instructions at all.');

        foreach ($matches[1] as $token) {
            $this->assertNotNull(
                AssistantIntent::fromPromptToken($token),
                "The prompt teaches \"{$token}\", which no intent answers to — PHP would throw that answer away.",
            );
        }
    }

    /**
     * The three the model is deliberately never taught. Asserted as a list
     * rather than left to a docblock: `evento` is a *write*, and the property
     * worth pinning is that free text cannot reach it — only the shortcut
     * table, which matches a fixed word and interprets nothing.
     */
    public function test_the_shortcut_only_intents_are_the_ones_meant_to_be(): void
    {
        $this->assertSame(
            [AssistantIntent::Resume, AssistantIntent::CreateEvent, AssistantIntent::Undo],
            array_values(array_filter(
                AssistantIntent::cases(),
                fn (AssistantIntent $intent) => $intent->promptToken() === null,
            )),
        );
    }

    /**
     * The values reach `assistant_messages.intent` and the offers in
     * `metadata`, so renaming one is a data migration over the stored rows —
     * both the column and the three intent paths inside `metadata`. Pinned
     * here so that is a decision rather than an accident.
     */
    public function test_the_stored_values_are_identifiers(): void
    {
        foreach (AssistantIntent::cases() as $intent) {
            $this->assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $intent->value);
            $this->assertSame(
                $intent->value,
                iconv('UTF-8', 'ASCII//TRANSLIT', $intent->value),
                "{$intent->name} carries an accent, which an identifier should not.",
            );
        }

        $this->assertNull(AssistantIntent::tryFrom('tarefa'));
        $this->assertSame(AssistantIntent::CreateTask, AssistantIntent::fromPromptToken('tarefa'));
    }

    private function instructions(): string
    {
        return (new ReflectionClass(IntentClassifier::class))->getConstant('INSTRUCTIONS');
    }
}
