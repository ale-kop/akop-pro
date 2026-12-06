<?php

namespace Tests\Feature;

use App\Enums\UsageFeature;
use App\Enums\UsageKind;
use App\Enums\WhatsAppCategory;
use App\Support\Usage\AiPricing;
use App\Support\Usage\ServiceAllowance;
use App\Support\Usage\WhatsAppPricing;
use Illuminate\Support\Carbon;
use Laravel\Ai\Responses\Data\TextUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The price tables themselves — the one test that reads the real
 * `config/akop.php` instead of a pinned copy.
 *
 * Every other test in the suite pins its own prices, so that a rate card
 * update breaks exactly one file instead of every file that happens to mention
 * money. This is that file. It does not check arithmetic; it checks that the
 * table still covers what the application actually does, which is the failure
 * nobody notices: an unpriced call is recorded with a null cost and simply
 * stops appearing in the totals.
 */
class UsagePricesTest extends TestCase
{
    /**
     * A model the app is configured to call, with no row in the price table,
     * is money spent and never counted. Changing `RECOMMENDATION_AI_MODEL` in the
     * environment is a one-line change that would do exactly that.
     *
     * @param  string  $config  the `services.*.model` key the service reads
     */
    #[DataProvider('configuredModels')]
    public function test_every_model_the_app_calls_has_a_price(string $config): void
    {
        $model = config("services.{$config}.model");

        $this->assertArrayHasKey(
            $model,
            config('akop.usage.ai_prices'),
            "O modelo {$model} (services.{$config}.model) não está na tabela de preços: as chamadas dele entram sem custo.",
        );
    }

    /**
     * And the same model as the *provider* names it back.
     *
     * The check above reads the config and could never have caught this: we ask
     * for `claude-haiku-4-5` and `AgentPrompted` answers
     * `claude-haiku-4-5-20251001`, which is what lands in `usage_events.model`
     * and what gets priced. Every Haiku call after the automatic path moved
     * onto it was recorded unpriced — silently, and on a change whose whole
     * point was to cut the bill, so the missing rows read as the cut working.
     *
     * @param  string  $config  the `services.*.model` key the service reads
     */
    #[DataProvider('configuredModels')]
    public function test_a_dated_snapshot_of_a_configured_model_is_still_priced(string $config): void
    {
        $model = config("services.{$config}.model");

        $usage = new TextUsage(inputTokens: 1_000, outputTokens: 100);

        $this->assertNotNull(
            AiPricing::costMicros("{$model}-20251001", $usage),
            "Um snapshot datado de {$model} entra sem custo: é o nome que o provedor devolve.",
        );

        // The alias's own price is what a snapshot inherits — not a different
        // number, and not zero.
        $this->assertSame(
            AiPricing::costMicros($model, $usage),
            AiPricing::costMicros("{$model}-20251001", $usage),
        );
    }

    /**
     * Only an eight-digit date is stripped, and only from the end.
     *
     * `claude-haiku-4-5` is itself full of digits and hyphens, so a looser rule
     * would happily price `claude-opus-5` off a `claude-opus` row that does not
     * exist — or worse, off one that does and costs something else entirely.
     */
    public function test_a_model_nobody_priced_is_still_unpriced(): void
    {
        $usage = new TextUsage(inputTokens: 1_000, outputTokens: 100);

        $this->assertNull(AiPricing::costMicros('gpt-5-turbo', $usage));
        $this->assertNull(AiPricing::costMicros('claude-haiku-4-5-2025', $usage));
        $this->assertNull(AiPricing::costMicros('inventado-99999999', $usage));
    }

    /**
     * Every `services.*` entry that names a model, read from the config file.
     *
     * It used to be a list written by hand, and it covered four features of
     * seven: the pending-request scan, the recommendation and the customer
     * answer could point at a model with no price and nothing failed. Read
     * from the file, a feature cannot be added without being covered. Data
     * providers run before the application boots, so the file is required
     * directly; only its keys are used here, never its values.
     *
     * @return array<string, array{0: string}>
     */
    public static function configuredModels(): array
    {
        $services = require dirname(__DIR__, 2).'/config/services.php';

        return collect($services)
            ->filter(fn (mixed $service): bool => is_array($service) && array_key_exists('model', $service))
            ->keys()
            ->mapWithKeys(fn (string $key): array => [$key => [$key]])
            ->all();
    }

    /**
     * Haiku 5.5's row is the ≤ 100K card. A prompt above it pays 5x, and
     * recording it at the small card's price would under-report it without
     * a trace. The whole prompt counts, cached tokens included — Anthropic
     * picks the card by prompt length.
     */
    public function test_a_prompt_past_the_card_it_was_priced_for_is_unpriced(): void
    {
        $this->assertNotNull(AiPricing::costMicros('claude-haiku-5-5', new TextUsage(inputTokens: 100_000, outputTokens: 100)));
        $this->assertNull(AiPricing::costMicros('claude-haiku-5-5', new TextUsage(inputTokens: 100_001, outputTokens: 100)));

        // Mostly cached still counts as a long prompt.
        $this->assertNull(AiPricing::costMicros('claude-haiku-5-5', new TextUsage(
            inputTokens: 120_000,
            outputTokens: 100,
            cacheReadInputTokens: 110_000,
        )));

        // A row with no ceiling has none.
        $this->assertNotNull(AiPricing::costMicros('claude-sonnet-5', new TextUsage(inputTokens: 500_000, outputTokens: 100)));
    }

    /**
     * Transcription used to be the deliberate exception, on the reading that
     * OpenAI billed it by audio duration rather than by token. A test said so,
     * and said that whoever added a price had to delete it and think about the
     * unit. This is that thought, kept.
     *
     * **The unit is audio tokens.** What settled it was not a page but
     * arithmetic on three real events from production: priced at $2.50/$10 per
     * million they come to $0.0037, $0.0065 and $0.0010, which converted back
     * through OpenAI's own "$0.006 / minute" estimate imply 37, 65 and 10
     * seconds of audio — ordinary WhatsApp voice notes. Had those been text
     * tokens the implied durations would have been absurd.
     *
     * The two methods agreeing is the whole basis for committing to the unit:
     * whichever way OpenAI actually bills, the figure comes out the same. This
     * test pins one of those events, so a rate edited to something the
     * per-minute estimate no longer corroborates fails here rather than
     * quietly restating a month.
     */
    public function test_transcription_is_priced_by_audio_token(): void
    {
        $usage = new TextUsage(inputTokens: 382, outputTokens: 555);

        $micros = AiPricing::costMicros(config('services.transcription.model'), $usage);

        $this->assertSame(6_505, $micros);

        // The cross-check, in the test rather than only in the comment: about a
        // minute of audio at OpenAI's own published estimate.
        $impliedSeconds = ($micros / 1_000_000) / 0.006 * 60;

        $this->assertEqualsWithDelta(65, $impliedSeconds, 5);
    }

    /**
     * Every WhatsApp feature has to land on a category the table can price.
     */
    public function test_every_whatsapp_feature_maps_to_a_priced_category(): void
    {
        $features = array_filter(
            UsageFeature::cases(),
            fn (UsageFeature $feature) => $feature->kind() === UsageKind::WhatsappOutbound,
        );

        $this->assertNotEmpty($features);

        foreach ($features as $feature) {
            $category = $feature->whatsappCategory();

            $this->assertNotNull($category, "A feature {$feature->value} não tem categoria do Meta.");
            $this->assertNotNull(
                WhatsAppPricing::costMicros($category),
                "A categoria {$category->value} não está na tabela de preços do WhatsApp.",
            );
        }
    }

    /**
     * Each bill is priced in the currency it is charged in. Anthropic and
     * OpenAI charge dollars; Meta invoices a Brazilian WABA in reais. Writing a
     * reais rate into a dollar table — or the reverse — is a figure wrong by a
     * factor of five that nothing else would notice.
     */
    public function test_ai_is_priced_in_dollars_and_whatsapp_in_reais(): void
    {
        $this->assertSame('USD', AiPricing::CURRENCY);
        $this->assertSame('BRL', WhatsAppPricing::currency());
    }

    /**
     * R$ 0.035 per message past the first 1,000 of the month, as given by the
     * owner on 2026-10-23. Both billed categories carry it: Meta's own words
     * are that service messages cost what utility ones do.
     */
    public function test_the_billed_whatsapp_categories_are_priced_at_the_brazilian_rate(): void
    {
        $this->assertSame(35_000, WhatsAppPricing::costMicros(WhatsAppCategory::Utility));
        $this->assertSame(35_000, WhatsAppPricing::costMicros(WhatsAppCategory::Service));
        $this->assertSame(1_000, ServiceAllowance::limit());
    }

    /**
     * Inside the allowance a message is free — zero, not null.
     */
    public function test_a_message_inside_the_allowance_costs_zero_and_not_unknown(): void
    {
        $this->assertSame(0, WhatsAppPricing::costMicros(WhatsAppCategory::Service, withinAllowance: true));
    }

    /**
     * Marketing has no price in reais yet, and the way that shows is a null,
     * not a dollar figure left in a reais table.
     */
    public function test_marketing_is_unpriced_until_its_rate_in_reais_is_known(): void
    {
        $this->assertNull(WhatsAppPricing::costMicros(WhatsAppCategory::Marketing));
    }

    /**
     * **The alarm clock.**
     *
     * Free-form replies are free today and Meta starts charging for them on
     * 2026-10-01, at the utility rate. Nothing in the code notices that date
     * passing: the price stays 0.0000, every assistant reply and every message
     * to a customer keeps being priced at zero, and the report reads like a
     * quiet month rather than like a meter that stopped.
     *
     * A comment would not have caught it. This does, on the first run after the
     * date — and it fails naming the number to write.
     */
    public function test_the_service_price_stops_being_zero_once_meta_starts_charging(): void
    {
        $billedFrom = Carbon::parse(WhatsAppPricing::SERVICE_MESSAGES_BILLED_FROM);

        if (now()->lt($billedFrom)) {
            $this->assertSame(
                0.0,
                (float) config('akop.usage.whatsapp_prices.service'),
                'O Meta ainda não cobra mensagens de atendimento — cobrar aqui superestimaria o custo.',
            );

            return;
        }

        $this->assertGreaterThan(
            0,
            (float) config('akop.usage.whatsapp_prices.service'),
            'Desde '.$billedFrom->format('d/m/Y').' o Meta cobra mensagens de atendimento à mesma tarifa de utilidade. '
            .'Confira a tabela vigente e escreva o valor em akop.usage.whatsapp_prices.service (era 0.0000 até 2026-09-30), '
            .'e suba akop.usage.version para que os meses anteriores continuem lidos pela tarifa antiga.',
        );
    }
}
