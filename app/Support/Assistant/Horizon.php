<?php

namespace App\Support\Assistant;

use App\Support\Week;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * How far ahead an agenda question is asking.
 *
 * "O que eu tenho amanhã?" and "o que eu tenho essa semana?" are the same
 * question over two different windows, and until this existed only the second
 * one had an answer — the agenda had one fixed range and every phrasing got the
 * whole week back.
 *
 * **Nothing here asks a model, and the phrase is never resolved by one.** The
 * classifier copies out the words the salesperson wrote ("amanhã", "quinta",
 * "dia 20") and this reads them, for the three reasons {@see DueDate} gives at
 * length: a naive `timestamp` column plus a São Paulo clock, a bounded shape
 * that does not need a model, and a failure that lands somewhere safe.
 *
 * That last one is the whole design of `read()`. A phrase nothing recognizes
 * falls back to the week — which is what every one of these questions answered
 * before — and the reply prints the window it actually used, so a phrase that
 * was misread is visible in the answer instead of silently changing what was
 * counted. A confidently wrong Thursday is the failure worth avoiding here.
 *
 * The day vocabulary is `DueDate`'s, unchanged and not copied: one table of
 * Brazilian date phrases, or two that drift until the same words mean different
 * days on two screens. Only the *week* phrases are read here first, because
 * `DueDate` answers "semana que vem" with next Monday — right for a deadline,
 * wrong for a question about a week.
 */
final class Horizon
{
    private function __construct(
        public readonly Carbon $day,
        public readonly bool $isWeek,
        public readonly string $label,
    ) {}

    /**
     * The window somebody asked about, or the week when they did not say.
     */
    public static function read(?string $phrase): self
    {
        $phrase = Str::of((string) $phrase)->ascii()->lower()->squish()
            ->trim(" \t\n\r\0\x0B?!.,;:")->value();

        if (blank($phrase) || self::matches($phrase, ['essa semana', 'esta semana', 'nessa semana', 'na semana', 'semana', 'minha semana'])) {
            return self::week(now(), 'Sua semana');
        }

        if (self::matches($phrase, ['semana que vem', 'proxima semana', 'semana seguinte', 'na semana que vem'])) {
            return self::week(now()->addWeek(), 'Semana que vem');
        }

        // Everything else is a day, in the one vocabulary this app has for
        // days. Null means nothing in the phrase was a date at all.
        $date = DueDate::parse($phrase);

        return $date ? self::day($date) : self::week(now(), 'Sua semana');
    }

    /**
     * @param  array<int, string>  $phrases
     */
    private static function matches(string $phrase, array $phrases): bool
    {
        return in_array($phrase, $phrases, true);
    }

    private static function week(Carbon $anchor, string $label): self
    {
        return new self($anchor->copy()->startOfDay(), isWeek: true, label: $label);
    }

    /**
     * The label names the day rather than echoing the word that was typed.
     *
     * Echoing reads friendlier and confirms less: somebody who typed "quinta"
     * meaning *next* Thursday is told nothing by the word "Quinta" coming back.
     * `DueDate::describe()` exists for exactly this — `10/09 (qui)` is
     * falsifiable on a phone screen where `10/09` is not — and "hoje"/"amanhã"
     * ride in front of it because those are the two days somebody reads as a
     * position rather than as a date.
     */
    private static function day(Carbon $date): self
    {
        $named = match (true) {
            $date->isToday() => 'Hoje — ',
            $date->isTomorrow() => 'Amanhã — ',
            default => '',
        };

        return new self($date->copy()->startOfDay(), isWeek: false, label: $named.DueDate::describe($date));
    }
}
