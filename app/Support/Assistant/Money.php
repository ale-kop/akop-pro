<?php

namespace App\Support\Assistant;

use Illuminate\Support\Str;

/**
 * A Brazilian salesperson's answer to "por quanto?", in cents.
 *
 * The counterpart to {@see Moment}, and it exists for the same reason: the
 * value that lands in a column must be produced by something with tests, never
 * by a model reading free text. Here there is no model at all — the question is
 * ours and the answer is one line — but the parsing is still the part that can
 * be wrong in a way nobody notices, because a wrong number looks exactly like a
 * right one on a dashboard.
 *
 * **Null is a real answer and the safe one.** Anything this cannot read with
 * certainty falls through to the ordinary assistant flow, where the salesperson
 * gets whatever they actually asked for. A deal with no value is a deal
 * somebody can be asked about again; a deal with the wrong value is a number in
 * the owner's pipeline that nobody will ever question.
 */
class Money
{
    /**
     * What a bare "mil" multiplies by — "12 mil", "12,5 mil".
     *
     * Only thousands, and deliberately not "milhão": a WhatsApp answer of "1,2
     * milhão" is rare enough in this product's market that supporting it buys
     * less than the chance of misreading "1,2 mi" as something else entirely.
     */
    private const THOUSAND = 1000;

    /**
     * @return ?int cents, or null when the text is not plainly an amount
     */
    public static function parse(string $text): ?int
    {
        $text = Str::of($text)->lower()->ascii()->squish()->value();

        // The currency and any word around it are dropped before the shape is
        // examined: "r$ 12.000,00" and "12000" have to reach the same place.
        $text = trim(preg_replace('/r\$\s*/', '', $text));

        $thousands = (bool) preg_match('/\b(mil)\b/', $text);
        $text = trim(preg_replace('/\b(mil|reais|conto|contos)\b/', '', $text));

        if (! preg_match('/^\d{1,3}(\.\d{3})*(,\d{1,2})?$|^\d+([.,]\d{1,2})?$/', $text)) {
            return null;
        }

        // pt-BR: the dot groups thousands and the comma is the decimal point.
        // A lone dot with two digits after it ("12.50") is the one ambiguous
        // shape and is read as a decimal, because somebody typing on a phone
        // keyboard reaches for the dot.
        $normalized = str_contains($text, ',')
            ? str_replace(',', '.', str_replace('.', '', $text))
            : (preg_match('/^\d+\.\d{1,2}$/', $text) ? $text : str_replace('.', '', $text));

        $amount = (float) $normalized * ($thousands ? self::THOUSAND : 1);

        // Zero is not a price and a negative cannot be typed through the shape
        // above; both land here as "not an answer" rather than as a value.
        return $amount > 0 ? (int) round($amount * 100) : null;
    }
}
