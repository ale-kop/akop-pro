<?php

namespace App\Support\Assistant;

use Illuminate\Support\Str;

/**
 * Reads "às 15h" off the end of "reunião com o João às 15h".
 *
 * The sibling of {@see DueDate}, written for the same reason and with the same
 * rule: **the model never resolves a clock**. Everything that class says about
 * dates holds here word for word — a naive `time` column, a bounded shape, and
 * a failure that lands in the safe direction, because an entry with no hour is
 * something anybody can look at and fix while an entry at the wrong hour is a
 * meeting somebody misses.
 *
 * Half the vocabulary exists because the assistant listens. Typed, an hour
 * arrives as `15h` or `15:30`; spoken, the transcript writes it out — "às três
 * da tarde", "às quinze horas". A version built against typed input alone
 * answers *sem horário* to every dictated one.
 *
 * **A bare number at the end is never an hour.** `dia 15` and `15` both end in
 * a number and neither is three in the afternoon, so every pattern here demands
 * a marker: an `h`, a colon, the word *horas*, a leading *às*, or a period of
 * the day. That single rule is what keeps this class from stealing dates from
 * `DueDate`, and it is what {@see Moment} depends on to run the two in either
 * order.
 */
class StartTime
{
    /**
     * Every pattern below starts here: the match may not begin in the middle of
     * a word or a number.
     *
     * Without it the optional "às" lead happily matches the last letter of the
     * word before, and `reunião quinta 15h30` comes back titled
     * "reunião quint" — the `a` eaten by `[àa]s?\s+`, silently, in the one place
     * nobody re-reads. `DueDate` carries the same guard for the same reason,
     * where the word it used to eat was the `na` at the end of *semana*.
     *
     * A lookbehind and not `\b`: under `/u` without `(*UCP)`, `à` is not a word
     * character, so `\bàs` would fail at the start of a string — exactly where
     * it has to succeed.
     */
    private const EDGE = '(?<![\p{L}\d])';

    /**
     * Hours as they are said out loud, including the feminine forms Brazilians
     * actually use with *hora* — "à uma", "às duas".
     *
     * Separate from `DueDate`'s day words rather than shared with them: that
     * table runs to 31 and answers a different question, and a single table
     * serving both would have to be read twice as carefully every time either
     * one changes.
     *
     * @return array<string, int>
     */
    private static function hourWords(): array
    {
        $words = [
            'zero' => 0,
            'uma' => 1, 'um' => 1,
            'duas' => 2, 'dois' => 2,
            'três' => 3, 'tres' => 3,
            'quatro' => 4, 'cinco' => 5, 'seis' => 6, 'sete' => 7,
            'oito' => 8, 'nove' => 9, 'dez' => 10, 'onze' => 11,
            'doze' => 12, 'treze' => 13, 'catorze' => 14, 'quatorze' => 14,
            'quinze' => 15, 'dezesseis' => 16, 'dezessete' => 17,
            'dezoito' => 18, 'dezenove' => 19, 'vinte' => 20,
        ];

        foreach (['uma' => 1, 'um' => 1, 'duas' => 2, 'dois' => 2, 'três' => 3, 'tres' => 3] as $word => $value) {
            $words['vinte e '.$word] = 20 + $value;
        }

        return $words;
    }

    /**
     * Splits a payload into what it says and what time it says it at.
     *
     * Read off the **end** only, exactly like `DueDate`: "reunião às 15h" is an
     * hour, "às 15h ele ligou" is somebody recounting their morning, and
     * treating the two alike would eat words out of a title.
     *
     * @return array{0: string, 1: ?string} the text with the hour removed, and "H:i"
     */
    public static function extract(string $text): array
    {
        $text = rtrim(Str::squish($text), " \t.!?;,…");

        foreach (self::patterns() as $pattern => $resolve) {
            if (! preg_match($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $time = $resolve(array_map(fn (array $match) => $match[0], $matches));

            if (! $time) {
                continue;
            }

            $remainder = trim(substr($text, 0, $matches[0][1]), " \t\n\r\0\x0B,;-–—");

            // The hour was the whole payload — "tarefa do João: 15h". There is
            // nothing left to call the entry once it is taken out, so it was
            // never a time; it is what they wrote down. Same judgement
            // `DueDate::extract()` makes about a bare date.
            if (blank($remainder)) {
                return [$text, null];
            }

            return [$remainder, $time];
        }

        return [$text, null];
    }

    /**
     * The hour in a phrase that is only an hour.
     *
     * `extract()` refuses a payload that is nothing but a time, which is right
     * when somebody is naming an entry and wrong when a phrase was handed over
     * *as* the time — which is exactly what `PendingRequestService` does with
     * the deadline it quotes back out of a conversation.
     */
    public static function parse(string $phrase): ?string
    {
        $phrase = rtrim(Str::squish($phrase), " \t.!?;,…");

        foreach (self::patterns() as $pattern => $resolve) {
            if (preg_match($pattern, $phrase, $matches) && $time = $resolve($matches)) {
                return $time;
            }
        }

        return null;
    }

    /**
     * Anchored at the end, most specific first — `15h30` has to be read as half
     * past three before the bare-hour pattern claims the 15 and leaves "30"
     * behind in the title.
     *
     * @return array<string, callable(array<int, string>): ?string>
     */
    private static function patterns(): array
    {
        $edge = self::EDGE;
        $lead = '(?:[àa]s?\s+)?';
        $hour = '(\d{1,2}|'.self::alternation(self::hourWords()).')';
        $period = '(manh[ãa]|tarde|noite|madrugada)';

        return [
            // 15:30 · 15h30 · às 15h30min · 15:30h
            "/\s*{$edge}{$lead}(\d{1,2})\s*[:h]\s*(\d{2})\s*(?:h|hs|min|m)?\s*$/iu" => self::clock(...),

            // 15h · 15hs · 15 horas · às 15hrs
            "/\s*{$edge}{$lead}(\d{1,2})\s*h(?:s|r?s?|oras?)?\s*$/iu" => fn (array $m) => self::at((int) $m[1], 0),

            // "às quinze horas" — words need the marker spelled out, because
            // "quinze" alone is a day of the month far more often than an hour.
            "/\s*{$edge}{$lead}{$hour}\s*(?:h|hs|horas?)\s*$/iu" => fn (array $m) => self::at(self::hourValue($m[1]), 0),

            // "às 3 da tarde", "nove da manhã", "oito da noite"
            "/\s*{$edge}{$lead}{$hour}\s+(?:da|de)\s+{$period}\s*$/iu" => self::inThePeriod(...),

            "/\s*{$edge}(?:ao\s+)?meio[\s-]?dia\s*$/iu" => fn () => '12:00',
            "/\s*{$edge}(?:[àa]\s+)?meia[\s-]?noite\s*$/iu" => fn () => '00:00',

            // The loosest form, and the reason it is last: a bare number is only
            // an hour when "às" says so.
            "/\s*{$edge}[àa]s\s+{$hour}\s*$/iu" => fn (array $m) => self::at(self::hourValue($m[1]), 0),
        ];
    }

    /**
     * @param  array<int, string>  $matches
     */
    private static function clock(array $matches): ?string
    {
        return self::at((int) $matches[1], (int) $matches[2]);
    }

    /**
     * Twelve-hour speech into a twenty-four-hour clock.
     *
     * "meio-dia" and "meia-noite" have their own patterns above, so 12 arriving
     * here carries a period somebody said out loud: "12 da manhã" is noon in
     * Brazilian speech and "12 da noite" is midnight.
     *
     * @param  array<int, string>  $matches
     */
    private static function inThePeriod(array $matches): ?string
    {
        $hour = self::hourValue($matches[1]);
        $period = Str::of($matches[2])->ascii()->lower()->value();

        if ($hour === null || $hour > 12) {
            return null;
        }

        return self::at(match ($period) {
            'tarde' => $hour < 12 ? $hour + 12 : $hour,
            'noite' => $hour === 12 ? 0 : ($hour < 12 ? $hour + 12 : $hour),
            'madrugada' => $hour === 12 ? 0 : $hour,
            default => $hour,
        }, 0);
    }

    /**
     * An hour written either way: "15" or "quinze".
     */
    private static function hourValue(string $token): ?int
    {
        $token = mb_strtolower(trim($token));

        return ctype_digit($token) ? (int) $token : (self::hourWords()[$token] ?? null);
    }

    /**
     * The one place a clock face is built, so an impossible one cannot be
     * written by a pattern that matched more than it meant to. Out of range is
     * a failed match, not a clamped value: "às 30" is not half past anything.
     */
    private static function at(?int $hour, int $minute): ?string
    {
        if ($hour === null || $hour < 0 || $hour > 23 || $minute > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * The words of a table as one alternation, longest first — so "vinte e
     * três" is read as 23 rather than as 20 with a stray "e três" left in the
     * title. Same helper, same reason, as `DueDate::alternation()`.
     *
     * @param  array<string, int>  $words
     */
    private static function alternation(array $words): string
    {
        $keys = array_keys($words);

        usort($keys, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return implode('|', array_map(fn (string $key) => preg_quote($key, '/'), $keys));
    }
}
