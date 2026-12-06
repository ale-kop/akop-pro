<?php

namespace App\Support\Usage;

/**
 * Micro-units on screen, in the currency each figure was charged in.
 *
 * Two decimals is the wrong default here and the reason is the whole point of
 * storing micros: the assistant's intent classifier costs about 1,500 of them
 * per call, and a console that rounded that to `US$ 0,00` would present the
 * cheapest feature — the one running on every single message — as free. So the
 * precision follows the number: cents once there are cents to show, four
 * decimals while there are not.
 *
 * **Two currencies, never converted.** Anthropic and OpenAI charge in dollars;
 * Meta invoices a Brazilian WABA in reais. Converting here would bake in an
 * exchange rate nobody chose and make two months incomparable, so a cost is
 * shown in the currency it has, and where one payer has both they sit side by
 * side. {@see sumByCurrency()} adds amounts only within a currency.
 */
class Money
{
    /**
     * The order amounts are listed in when one line has both, and the symbol
     * each currency is written with.
     */
    private const SYMBOLS = [
        'USD' => 'US$ ',
        'BRL' => 'R$ ',
    ];

    /**
     * @param  int|null  $micros  null means unpriced — which is not zero
     */
    public static function format(string $currency, ?int $micros): string
    {
        if ($micros === null) {
            return '—';
        }

        $units = $micros / 1_000_000;

        // Under one unit and not exactly zero: four decimals, so the digits
        // that carry the information survive. Most single rows on this screen
        // live there — a long model call is $0.031, the classifier $0.0015, a message
        // R$ 0.035 — and at two decimals the first loses a tenth of itself
        // while the second disappears entirely. An exact zero keeps two
        // decimals, because free is a round number and reads better as one.
        $decimals = ($micros !== 0 && abs($units) < 1) ? 4 : 2;

        return (self::SYMBOLS[$currency] ?? $currency.' ').number_format($units, $decimals, ',', '.');
    }

    public static function usd(?int $micros): string
    {
        return static::format('USD', $micros);
    }

    /**
     * One payer's amount, which may be in more than one currency.
     *
     * Empty is shown as a zero dollar amount, as it always was: an organization
     * with no spend is a row that reads `US$ 0,00`, not a gap.
     *
     * @param  array<string, int>  $byCurrency  micros keyed by currency
     */
    public static function each(array $byCurrency): string
    {
        if ($byCurrency === []) {
            return static::format('USD', 0);
        }

        uksort($byCurrency, fn (string $a, string $b) => static::rank($a) <=> static::rank($b));

        return collect($byCurrency)
            ->map(fn (int $micros, string $currency) => static::format($currency, $micros))
            ->implode(' · ');
    }

    /**
     * Adds amounts column-wise: dollars with dollars and reais with reais.
     *
     * This is the only addition that exists. It never turns two currencies into
     * one number, which is what keeps `OrganizationUsage` honest about having no
     * `total()`.
     *
     * @param  iterable<array<string, int>>  $amounts
     * @return array<string, int>
     */
    public static function sumByCurrency(iterable $amounts): array
    {
        $sum = [];

        foreach ($amounts as $byCurrency) {
            foreach ($byCurrency as $currency => $micros) {
                $sum[$currency] = ($sum[$currency] ?? 0) + $micros;
            }
        }

        return $sum;
    }

    private static function rank(string $currency): int
    {
        $position = array_search($currency, array_keys(self::SYMBOLS), true);

        return $position === false ? count(self::SYMBOLS) : $position;
    }
}
