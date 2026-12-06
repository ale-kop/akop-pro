<?php

namespace App\Support\Usage;

use Laravel\Ai\Responses\Data\TextUsage;

/**
 * Turns a provider's token counts into money.
 *
 * **The unit is micro-dollars (1e-6 USD), and it makes the arithmetic exact.**
 * Prices are quoted per million tokens, so `tokens × price_per_MTok` *is* the
 * cost in micros with no scaling factor at all: 8,000 tokens at $2/MTok is
 * 16,000 micros — $0.016. Integers throughout, because money is never a float
 * and because the cheapest call here (the assistant's intent classifier) costs
 * on the order of 1,500 micros — in cents it would round to zero and the whole
 * channel would look free.
 *
 * A model absent from the table returns null rather than zero. "We do not know
 * what this cost" and "this cost nothing" are different facts, and a report
 * that conflates them under-reports the bill without saying so.
 *
 * **The table assumes standard pricing, and the lookup has no way to notice
 * otherwise.** Anthropic's Batch API costs half, so a batched call priced here
 * would be reported at exactly twice what it cost — silently, because nothing
 * in `AgentPrompted` says which endpoint answered. Adopting Batch therefore
 * means adding a rate column *and* a way for the caller to declare it, in the
 * same change; pricing it afterwards is a month of doubled figures nobody can
 * tell from a month of doubled usage.
 *
 * Worth knowing before that is attempted: `laravel/ai` 1.2 has no
 * Batch support at all, so those calls would leave the package — and
 * `AgentPrompted` is the whole meter. The optimisation and the blind spot
 * arrive together.
 */
class AiPricing
{
    /**
     * What every figure this class returns is denominated in. Anthropic and
     * OpenAI bill in dollars, and the column that stores the result says so per
     * row (`usage_events.currency`) because WhatsApp is no longer in dollars.
     */
    public const CURRENCY = 'USD';

    /**
     * Cost in micro-dollars, or null when the model has no published price here.
     */
    public static function costMicros(?string $model, TextUsage $usage): ?int
    {
        $prices = static::pricesFor($model);

        if (! $prices) {
            return null;
        }

        // A row priced for prompts up to a size (Haiku 5.5's ≤ 100K card) does
        // not know the price above it. The whole prompt decides which card
        // applies, cached tokens included, so this reads `inputTokens` and not
        // the uncached share the cost line below uses.
        if (isset($prices['max_prompt_tokens']) && $usage->inputTokens > $prices['max_prompt_tokens']) {
            return null;
        }

        // `inputTokens` includes the cached and cache-written tokens and
        // `outputTokens` includes the reasoning ones (both are subsets), so
        // the input is split before it is priced and reasoning is never added:
        // either would bill the same tokens twice.
        return static::price($prices, 'input', $usage->uncachedInputTokens())
            + static::price($prices, 'output', $usage->outputTokens)
            + static::price($prices, 'cache_write_5m', $usage->cacheWriteInputTokens ?? 0)
            + static::price($prices, 'cache_read', $usage->cacheReadInputTokens ?? 0);
    }

    /**
     * The table row for a model, by the name the *provider* answered with.
     *
     * We ask for an alias and are told a snapshot: `claude-haiku-4-5` goes out
     * and `claude-haiku-4-5-20251001` comes back on `AgentPrompted`, which is
     * what gets written to `usage_events.model` and what this is asked to
     * price. An exact-match lookup misses, and a miss is null — so every Haiku
     * call since the automatic path moved onto it was recorded as *unpriced*.
     *
     * The failure is the quiet one this class's docblock already warns about
     * from the other direction. Nothing errors, the tokens are kept, and the
     * only symptom is a spend report whose total is too small — which, on a
     * change whose whole point was to cut the bill, reads like the cut working.
     *
     * The exact name is still tried first, so a snapshot given its own price
     * beats the alias it belongs to. Only the eight-digit date is stripped, and
     * only from the end: `claude-haiku-4-5` is itself full of digits and
     * hyphens, and a looser rule would price `claude-opus-5` off `claude-opus`.
     */
    private static function pricesFor(?string $model): ?array
    {
        $prices = config('akop.usage.ai_prices');

        return $prices[$model]
            ?? $prices[preg_replace('/-\d{8}$/', '', (string) $model)]
            ?? null;
    }

    /**
     * The units column — kept whether or not the model could be priced, because
     * tokens are the measurement and the price is only an interpretation of it.
     * A model that gets a price later can have its history re-read from these.
     *
     * @return array<string, int>
     */
    public static function units(TextUsage $usage): array
    {
        return [
            'input_tokens' => $usage->uncachedInputTokens(),
            'output_tokens' => $usage->outputTokens,
            'cache_write_tokens' => $usage->cacheWriteInputTokens ?? 0,
            'cache_read_tokens' => $usage->cacheReadInputTokens ?? 0,
            'reasoning_tokens' => $usage->reasoningTokens ?? 0,
        ];
    }

    /**
     * @param  array<string, float>  $prices
     */
    private static function price(array $prices, string $column, int $tokens): int
    {
        if ($tokens <= 0) {
            return 0;
        }

        // The float lives here and nowhere else: config is written in dollars
        // so it can be diffed against Anthropic's published table by eye, and
        // is converted to an integer rate before it ever multiplies a token
        // count.
        $microsPerMillionTokens = (int) round(($prices[$column] ?? 0) * 1_000_000);

        return intdiv($tokens * $microsPerMillionTokens, 1_000_000);
    }
}
