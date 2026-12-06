<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Seven days, Monday to Sunday.
 *
 * The rule lived as a private constant on `DashboardOverviewService`, which was
 * the only thing that needed it. The calendar needs the same rule, and a second
 * copy of "the week a salesperson plans runs Monday to Sunday" is the kind of
 * drift nobody notices until two screens disagree about which week a Sunday
 * task belongs to — so it moved here rather than being repeated.
 *
 * Stating the boundary explicitly also takes it off the display locale, where a
 * future `Carbon::setLocale()` would otherwise move every user's agenda by a
 * day with nothing in either file changing.
 */
final class Week
{
    /**
     * Both ends stated, and not one derived from the other.
     *
     * `startOfWeek()` takes the day a week *begins* on and `endOfWeek()` the
     * day it *ends* on — passing the same constant to both silently produces a
     * Sunday-to-Sunday week, which looks almost right in a label and puts every
     * Monday task in the wrong column.
     */
    public const STARTS_ON = CarbonInterface::MONDAY;

    /**
     * The weekend belongs to the week it closes, not the one it opens.
     */
    public const ENDS_ON = CarbonInterface::SUNDAY;

    private function __construct(
        public readonly Carbon $start,
        public readonly Carbon $end,
    ) {}

    /**
     * The week containing a date — today's when the date is absent or is not a
     * date at all.
     *
     * Unparseable input falls back to the current week rather than throwing:
     * this reads a query string, and a hand-edited `?filter[week]=ontem` should
     * show somebody this week, not a 500.
     */
    public static function containing(?string $date = null): self
    {
        $anchor = rescue(
            fn () => filled($date) ? Carbon::parse($date) : now(),
            fn () => now(),
            report: false,
        );

        return new self(
            $anchor->copy()->startOfWeek(self::STARTS_ON)->startOfDay(),
            $anchor->copy()->endOfWeek(self::ENDS_ON)->endOfDay(),
        );
    }

    /**
     * @return array<int, Carbon> the seven days, Monday first
     */
    public function days(): array
    {
        return collect(range(0, 6))
            ->map(fn (int $offset) => $this->start->copy()->addDays($offset))
            ->all();
    }

    public function previous(): self
    {
        return self::containing($this->start->copy()->subWeek()->toDateString());
    }

    public function next(): self
    {
        return self::containing($this->start->copy()->addWeek()->toDateString());
    }

    public function isCurrent(): bool
    {
        return now()->betweenIncluded($this->start, $this->end);
    }

    /**
     * The weekday, three letters, in Portuguese.
     *
     * Spelled out here rather than through Carbon's localized formatter, which
     * answers in whatever locale the process happens to be running under — and
     * both readers of this are a Brazilian salesperson either way.
     */
    public static function weekdayShort(Carbon $date): string
    {
        return ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'][$date->dayOfWeek];
    }

    /**
     * "1 – 7 de setembro" — and both months when the week straddles one, which
     * is exactly the week somebody is most likely to misread.
     */
    public function label(): string
    {
        $months = [
            1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho',
            'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro',
        ];

        $from = $this->start->day.($this->start->month === $this->end->month ? '' : ' de '.$months[$this->start->month]);

        return "{$from} – {$this->end->day} de {$months[$this->end->month]} de {$this->end->year}";
    }
}
