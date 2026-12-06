<?php

namespace App\Support\Assistant;

use App\Support\Week;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Reads "sexta" off the end of "ligar sobre a proposta sexta".
 *
 * **The model never does this**, and that is the point of the class rather than
 * an implementation detail. Three reasons, in the order they matter:
 *
 * - Every `timestamp` in this app is Postgres's naive type and
 *   `config('app.timezone')` is America/Sao_Paulo. A model resolving a date
 *   against its own idea of "today" writes a value that reads back a day off,
 *   with nothing raised anywhere — the same shape of bug
 *   `ConnectWhatsappAccount::tokenExpiresAt()` already hit once.
 * - The shape is bounded. The assistant pays a model to read a salesperson's
 *   question because a question has unbounded shape; a Brazilian date phrase
 *   does not, and the onboarding script makes the same argument for having no
 *   classifier at all.
 * - **The failure is safe in the right direction.** A phrase this does not
 *   recognize leaves the task with no due date, which the reply says out loud
 *   and anybody can fix. A confidently wrong date is the failure that costs
 *   trust, and it is the one a model would produce.
 *
 * The patterns carry their own accents (`amanh[ãa]`) instead of folding the
 * subject first, because the text has to come back out with what was typed in
 * it — folding would return a title spelled `ligar sobre a proposta` in one
 * place and `ligacao` in another.
 *
 * **Half of this vocabulary exists because the assistant listens.** Typed, a
 * deadline arrives as `09/09` or `dia 9`; spoken, the transcript writes it out
 * — "no dia nove de setembro". The first version of this class was written
 * against typed input only and silently answered *sem prazo* to every dictated
 * date, which is the safe direction to fail but the wrong answer. Numbers as
 * words and months by name are therefore first-class here, not a nicety.
 */
class DueDate
{
    /**
     * The day relative phrases count from, while `parse()` is reading one said
     * on another day. Null is today.
     */
    private static ?Carbon $reference = null;

    /**
     * Every pattern below starts here: the match may not begin in the middle of
     * a word or a number.
     *
     * The lead is a list of little words, and two of them live inside ordinary
     * ones — `na` at the end of *semana*, `em` at the end of *ontem*. Without
     * the guard, "fechar a semana 15/09" came back titled "fechar a sema", the
     * date correct and two letters gone, in the one field nobody re-reads before
     * saving. {@see StartTime} carries the same constant for the same reason.
     *
     * A lookbehind and not `\b`: under `/u` without `(*UCP)` an accented letter
     * is not a word character, so `\bat[ée]` would behave differently depending
     * on which spelling somebody typed.
     */
    private const EDGE = '(?<![\p{L}\d])';

    /**
     * A moment that is today, as a whole phrase and nothing else.
     *
     * **Only `parse()` reads this**, because only there has somebody already
     * said the phrase is the date. At the end of a typed task "agora" is
     * usually just a word ("ver o que ele quer agora"), and taking it off would
     * eat the title. Bare "já" and "logo" stay out for the same reason from the
     * other side: "já" is as often "already" as "now".
     */
    private const TODAY_PHRASE = '/^(?:(?:para|pra|at[ée])\s+)?(?:agora(?:\s+mesmo)?|agorinha|daqui\s+(?:a\s+)?pou(?:co|quinho)|j[áa]\s+j[áa]|(?:hoje\s+)?mais\s+tarde|logo\s+mais|(?:n?o\s+)?(?:fim|final)\s+do\s+dia)$/iu';

    /**
     * "Essa semana", "até o fim da semana": Friday (owner, 2026-11-09), as "fim
     * do mês" is the last day of the month. A whole phrase, and only `parse()`
     * reads it, for {@see TODAY_PHRASE}'s reason: "como foi essa semana" is a
     * task with no date in it.
     */
    private const THIS_WEEK_PHRASE = '/^(?:ainda\s+)?(?:(?:para|pra|at[ée])\s+)?(?:(?:o|no|ao)\s+)?(?:(?:fim|final)\s+d(?:a|essa|esta)\s+semana|n?(?:essa|esta)\s+semana)$/iu';

    /**
     * The part of the day after a date: "amanhã de manhã", "hoje à noite".
     *
     * Every pattern is anchored at the end, so these words hid the day behind
     * them and the entry fell to the three-day guess. **Only `parse()` takes
     * them off**, for {@see TODAY_PHRASE}'s reason: at the end of a typed task
     * they can be the task. The hour is not guessed from them.
     */
    private const PART_OF_DAY = '/\s+(?:(?:de|pela)\s+manh[ãa]|(?:[àa]|de|pela)\s+(?:tarde|noite)|(?:bem\s+)?ced(?:o|inho)|(?:(?:at[ée]\s+)?o|no|ao)\s+(?:fim|final)\s+do\s+dia)$/iu';

    /**
     * pt-BR weekday → the constant Carbon's `next()` wants.
     */
    private const WEEKDAYS = [
        'domingo' => Carbon::SUNDAY,
        'segunda' => Carbon::MONDAY,
        'terca' => Carbon::TUESDAY,
        'quarta' => Carbon::WEDNESDAY,
        'quinta' => Carbon::THURSDAY,
        'sexta' => Carbon::FRIDAY,
        'sabado' => Carbon::SATURDAY,
    ];

    /**
     * Splits a payload into what to do and when.
     *
     * The date is only ever read off the **end**: "ligar sexta" is a date,
     * "sexta ele pediu proposta" is somebody recounting a conversation, and
     * treating the two the same would silently eat a word out of the title.
     *
     * Trailing sentence punctuation goes first, on the payload and therefore on
     * the title too — a task called "fazer uma visita" reads better than one
     * called "fazer uma visita." and nothing downstream wanted the stop.
     *
     * @return array{0: string, 1: ?Carbon} the text with the date phrase removed, and the date
     */
    public static function extract(string $text): array
    {
        // Every pattern below is anchored at the end, so a full stop is enough
        // to hide the date behind it — and a transcript ends in one almost
        // every time. Typed, "ligar sexta." failed the same way; the reported
        // case survived only because that payload happened to come back
        // without the stop the person had said.
        $text = rtrim(Str::squish($text), " \t.!?;,…");

        foreach (self::patterns() as $pattern => $resolve) {
            if (! preg_match($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $date = $resolve(array_map(fn (array $match) => $match[0], $matches));

            if (! $date) {
                continue;
            }

            $remainder = trim(substr($text, 0, $matches[0][1]), " \t\n\r\0\x0B,;-–—");

            // The phrase was the whole payload: "tarefa do João: sexta". There
            // is no task left once the date is taken out, so it was never a
            // date — it is what they wrote down.
            if (blank($remainder)) {
                return [$text, null];
            }

            return [$remainder, $date];
        }

        return [$text, null];
    }

    /**
     * The date in a phrase that is only a date.
     *
     * `extract()` refuses a payload that is nothing but a date, and it is right
     * to: "tarefa do João: sexta" leaves no task once the word is taken out, so
     * the word was the task. That judgement is wrong the moment a phrase is
     * handed over *as* the date, which is what `PendingRequestService` does —
     * it quotes the customer's own deadline back ("até sexta") and asks what day
     * that is. Same patterns, without the rule about what is left over.
     *
     * `$on` is the day the phrase was said. "Até sexta" in a message from
     * September is a Friday in September — read against today it would be a
     * deadline the customer never gave. Null counts from today.
     */
    public static function parse(string $phrase, ?Carbon $on = null): ?Carbon
    {
        $phrase = rtrim(Str::squish($phrase), " \t.!?;,…");

        $previous = self::$reference;
        self::$reference = $on?->copy()->startOfDay();

        try {
            if (preg_match(self::TODAY_PHRASE, $phrase)) {
                return self::today();
            }

            $phrase = preg_replace(self::PART_OF_DAY, '', $phrase);

            if (preg_match(self::THIS_WEEK_PHRASE, $phrase)) {
                return self::fridayOfThisWeek();
            }

            foreach (self::patterns() as $pattern => $resolve) {
                if (preg_match($pattern, $phrase, $matches) && $date = $resolve($matches)) {
                    return $date;
                }
            }

            return null;
        } finally {
            self::$reference = $previous;
        }
    }

    /**
     * How a parsed date is shown back before anything is written.
     *
     * The weekday is the point: `04/09` is unfalsifiable on a phone screen,
     * while `04/09 (sex)` is what somebody who meant Friday can actually check.
     * The weekday names come from `Week`, which the calendar reads too — a
     * second copy of them is a second place for "qua" to become "Wed".
     */
    public static function describe(Carbon $date): string
    {
        return $date->format('d/m').' ('.Week::weekdayShort($date).')';
    }

    /**
     * Days as they are said out loud.
     *
     * Both spellings of "três" are keys rather than one accent-tolerant
     * pattern, because the same table answers the *lookup* after the match —
     * a regex class in a key would have to be undone to read the number back.
     *
     * @return array<string, int>
     */
    private static function dayWords(): array
    {
        $units = [
            'um' => 1, 'dois' => 2, 'três' => 3, 'tres' => 3, 'quatro' => 4,
            'cinco' => 5, 'seis' => 6, 'sete' => 7, 'oito' => 8, 'nove' => 9,
        ];

        $words = [
            // The one Brazilians say instead of "um" for a first of the month.
            'primeiro' => 1,
            ...$units,
            'dez' => 10, 'onze' => 11, 'doze' => 12, 'treze' => 13,
            'catorze' => 14, 'quatorze' => 14, 'quinze' => 15, 'dezesseis' => 16,
            'dezessete' => 17, 'dezoito' => 18, 'dezenove' => 19,
            'vinte' => 20, 'trinta' => 30,
        ];

        foreach ($units as $word => $value) {
            $words['vinte e '.$word] = 20 + $value;
        }

        $words['trinta e um'] = 31;

        return $words;
    }

    /**
     * Months by name and by the three letters a calendar abbreviates them to.
     *
     * `dez` is both "ten" and December, and nothing has to disambiguate it:
     * position does. A day token is only ever read before "de", a month only
     * ever after it.
     *
     * @return array<string, int>
     */
    private static function months(): array
    {
        return [
            'janeiro' => 1, 'jan' => 1,
            'fevereiro' => 2, 'fev' => 2,
            'março' => 3, 'marco' => 3, 'mar' => 3,
            'abril' => 4, 'abr' => 4,
            'maio' => 5, 'mai' => 5,
            'junho' => 6, 'jun' => 6,
            'julho' => 7, 'jul' => 7,
            'agosto' => 8, 'ago' => 8,
            'setembro' => 9, 'set' => 9,
            'outubro' => 10, 'out' => 10,
            'novembro' => 11, 'nov' => 11,
            'dezembro' => 12, 'dez' => 12,
        ];
    }

    /**
     * The words of a table as one alternation, longest first — so "vinte e um"
     * is read as the 21st rather than as the 20th with a stray "e um" left in
     * the title.
     *
     * @param  array<string, int>  $words
     */
    private static function alternation(array $words): string
    {
        $keys = array_keys($words);

        usort($keys, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return implode('|', array_map(fn (string $key) => preg_quote($key, '/'), $keys));
    }

    /**
     * A day written either way: "9" or "nove".
     */
    private static function dayValue(string $token): ?int
    {
        $token = mb_strtolower(trim($token));

        return ctype_digit($token) ? (int) $token : (self::dayWords()[$token] ?? null);
    }

    /**
     * A calendar date, with no year meaning the next time it comes round.
     *
     * Typing 15/09 on the 20th of September is somebody planning, not
     * backdating — and the same holds for saying "quinze de setembro".
     */
    private static function build(?int $day, ?int $month, ?int $year): ?Carbon
    {
        if (! $day || ! $month || ! checkdate($month, $day, $year ?? self::today()->year)) {
            return null;
        }

        $date = self::today()->setDate($year ?? self::today()->year, $month, $day)->startOfDay();

        return $year === null && $date->lt(self::today()) ? $date->addYear() : $date;
    }

    /**
     * Anchored at the end, most specific first — `dia 20/09` has to be read as
     * a date before `dia 20` gets to claim the 20th of this month.
     *
     * @return array<string, callable(array<int, string>): ?Carbon>
     */
    private static function patterns(): array
    {
        $edge = self::EDGE;
        $lead = '(?:at[ée]|para|pra|pro|no|na|em|no\s+dia)?\s*';
        $day = '(\d{1,2}|'.self::alternation(self::dayWords()).')';
        $month = '('.self::alternation(self::months()).')';
        $weekday = '(segunda|ter[çc]a|quarta|quinta|sexta|s[áa]bado|domingo)(?:[\s-]*feira)?';
        $nextWeek = '(?:semana\s+que\s+vem|pr[óo]xima\s+semana)';

        return [
            "/\s*{$edge}{$lead}(\d{1,2})[\/\-\.](\d{1,2})(?:[\/\-\.](\d{2,4}))?\s*$/iu" => self::explicit(...),

            // "nove de setembro", "dia 9 de setembro", "primeiro de outubro de
            // 2027" — the shape a transcript produces, and the one a person
            // types when they are not thinking in slashes.
            "/\s*{$edge}{$lead}(?:dia\s+)?{$day}\s+de\s+{$month}(?:\s+de\s+(\d{4}))?\s*$/iu" => self::spelled(...),

            "/\s*{$edge}{$lead}hoje\s*$/iu" => fn () => self::today(),
            "/\s*{$edge}{$lead}depois\s+de\s+amanh[ãa]\s*$/iu" => fn () => self::today()->addDays(2),
            "/\s*{$edge}{$lead}amanh[ãa]\s*$/iu" => fn () => self::today()->addDay(),

            // Before the two below, each of which would take half of this: one
            // read "terça da semana que vem" as next Monday, the other read
            // "semana que vem na terça" as the coming Tuesday.
            "/\s*{$edge}{$lead}{$weekday}\s+(?:da|na)\s+{$nextWeek}\s*$/iu" => self::weekdayNextWeek(...),
            "/\s*{$edge}{$lead}{$nextWeek},?\s+(?:na\s+|no\s+)?{$weekday}\s*$/iu" => self::weekdayNextWeek(...),

            "/\s*{$edge}{$lead}{$nextWeek}\s*$/iu" => fn () => self::today()->next(Carbon::MONDAY),
            "/\s*{$edge}{$lead}(?:fim|final)\s+do\s+m[êe]s\s*$/iu" => fn () => self::today()->endOfMonth()->startOfDay(),
            "/\s*{$edge}(?:daqui\s+a|em)\s+(\d{1,3})\s+dias?\s*$/iu" => fn (array $m) => self::today()->addDays((int) $m[1]),
            "/\s*{$edge}{$lead}(segunda|ter[çc]a|quarta|quinta|sexta|s[áa]bado|domingo)(?:[\s-]*feira)?(?:\s+que\s+vem|\s+pr[óo]xima)?\s*$/iu" => self::weekday(...),
            // Requires the literal "dia", which is what keeps a bare "dez" or
            // "vinte" at the end of a sentence from being read as a date.
            "/\s*{$edge}{$lead}dia\s+{$day}\s*$/iu" => self::dayOfMonth(...),
        ];
    }

    /**
     * `now()` and not `today()`: the former follows `config('app.timezone')`,
     * which is what every other clock in this app reads.
     */
    private static function today(): Carbon
    {
        return self::$reference?->copy() ?? now()->startOfDay();
    }

    /**
     * Strictly after today, always.
     *
     * "Sexta" said on a Friday means the coming Friday, not the one already
     * half over — a due date in the past is never what somebody just typed.
     */
    private static function weekday(array $matches): ?Carbon
    {
        $day = Str::of($matches[1])->ascii()->lower()->value();

        return isset(self::WEEKDAYS[$day]) ? self::today()->next(self::WEEKDAYS[$day]) : null;
    }

    /**
     * Today on a Friday. On a weekend this week is over, so the coming Friday.
     */
    private static function fridayOfThisWeek(): Carbon
    {
        $today = self::today();

        return $today->isFriday() ? $today : $today->next(Carbon::FRIDAY);
    }

    /**
     * That weekday in the week after this one, counted from its Monday.
     */
    private static function weekdayNextWeek(array $matches): ?Carbon
    {
        $day = self::WEEKDAYS[Str::of($matches[1])->ascii()->lower()->value()] ?? null;

        if ($day === null) {
            return null;
        }

        $monday = self::today()->next(Carbon::MONDAY);

        return $day === Carbon::MONDAY ? $monday : $monday->next($day);
    }

    /**
     * "Dia 20" — this month while that is still ahead, next month once it is
     * behind. Clamped to the month's length, so "dia 31" in April is the 30th
     * rather than a rollover into May.
     */
    private static function dayOfMonth(array $matches): ?Carbon
    {
        $day = self::dayValue($matches[1]);

        if (! $day || $day > 31) {
            return null;
        }

        $month = $day < self::today()->day
            ? self::today()->addMonthNoOverflow()->startOfMonth()
            : self::today()->startOfMonth();

        return $month->setDay(min($day, $month->daysInMonth));
    }

    /**
     * `15/09`, `15/09/26`, `15-09-2026`.
     *
     * With no year given, a date already behind is next year's — typing 15/09
     * on the 20th of September is somebody planning, not backdating.
     */
    private static function explicit(array $matches): ?Carbon
    {
        $year = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : null;

        return self::build(
            (int) $matches[1],
            (int) $matches[2],
            $year !== null && $year < 100 ? $year + 2000 : $year,
        );
    }

    /**
     * "nove de setembro" — a day and a month, either of them in words.
     */
    private static function spelled(array $matches): ?Carbon
    {
        return self::build(
            self::dayValue($matches[1]),
            self::months()[mb_strtolower($matches[2])] ?? null,
            isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : null,
        );
    }
}
