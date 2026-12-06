<?php

namespace Tests\Feature;

use App\Support\Week;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The week rule, which two screens now read.
 *
 * It was a private constant on `DashboardOverviewService` and had no test of
 * its own — the agenda's boundary was only ever asserted through what the
 * dashboard happened to show.
 */
class WeekTest extends TestCase
{
    /**
     * Monday to Sunday, and the weekend belongs to the week it closes.
     *
     * `startOfWeek()` takes the day a week begins on and `endOfWeek()` the day
     * it ends on. Passing the same constant to both — which is what the first
     * draft of this class did — yields a Sunday-to-Sunday week that reads
     * almost right in a label and puts every Monday task in the wrong column.
     */
    #[DataProvider('anchors')]
    public function test_a_week_runs_monday_to_sunday(string $anchor, string $monday, string $sunday): void
    {
        $this->travelTo(Carbon::parse($anchor));

        $week = Week::containing();

        $this->assertSame($monday, $week->start->toDateString());
        $this->assertSame($sunday, $week->end->toDateString());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function anchors(): array
    {
        return [
            'meio da semana' => ['2026-09-03', '2026-08-31', '2026-09-06'],
            'segunda-feira' => ['2026-09-07', '2026-09-07', '2026-09-13'],
            // The one that a Sunday-first week gets wrong: it belongs to the
            // week ending on it, not the one starting on it.
            'domingo' => ['2026-09-06', '2026-08-31', '2026-09-06'],
        ];
    }

    public function test_it_hands_back_seven_days_starting_on_monday(): void
    {
        $this->travelTo(Carbon::parse('2026-09-03'));

        $days = Week::containing()->days();

        $this->assertCount(7, $days);
        $this->assertSame('2026-08-31', $days[0]->toDateString());
        $this->assertSame('2026-09-06', $days[6]->toDateString());
        $this->assertSame(['seg', 'ter', 'qua', 'qui', 'sex', 'sáb', 'dom'], array_map(Week::weekdayShort(...), $days));
    }

    public function test_it_moves_a_whole_week_at_a_time(): void
    {
        $this->travelTo(Carbon::parse('2026-09-03'));

        $week = Week::containing();

        $this->assertSame('2026-08-24', $week->previous()->start->toDateString());
        $this->assertSame('2026-09-07', $week->next()->start->toDateString());
    }

    public function test_the_label_names_both_months_when_the_week_straddles_one(): void
    {
        $this->travelTo(Carbon::parse('2026-09-03'));

        $this->assertSame('31 de agosto – 6 de setembro de 2026', Week::containing()->label());
        $this->assertSame('7 – 13 de setembro de 2026', Week::containing('2026-09-10')->label());
    }

    public function test_only_the_week_holding_today_is_the_current_one(): void
    {
        $this->travelTo(Carbon::parse('2026-09-03'));

        $this->assertTrue(Week::containing()->isCurrent());
        $this->assertFalse(Week::containing()->next()->isCurrent());
        // Sunday night still belongs to this week.
        $this->assertTrue(Week::containing('2026-09-06')->isCurrent());
    }

    /**
     * It reads a query string, so unparseable input is somebody editing a URL.
     */
    public function test_something_that_is_not_a_date_falls_back_to_this_week(): void
    {
        $this->travelTo(Carbon::parse('2026-09-03'));

        $this->assertSame('2026-08-31', Week::containing('ontem')->start->toDateString());
        $this->assertSame('2026-08-31', Week::containing('')->start->toDateString());
    }
}
