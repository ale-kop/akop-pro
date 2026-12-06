<?php

namespace Tests\Feature;

use App\Support\Assistant\Horizon;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The phrase-to-window reader behind "o que eu tenho amanhã?".
 *
 * Every case here is a phrase a salesperson types and a window PHP resolves —
 * no model is involved at any point, which is the property the class exists for.
 */
class HorizonTest extends TestCase
{
    /**
     * A Wednesday, so "quinta" is tomorrow-but-one and the week has both ends
     * visible from it.
     */
    private const TODAY = '2026-09-09 10:00:00';

    #[DataProvider('phrases')]
    public function test_it_reads_the_window_somebody_asked_about(
        ?string $phrase,
        string $label,
        bool $isWeek,
        ?string $day,
    ): void {
        $this->travelTo(Carbon::parse(self::TODAY));

        $horizon = Horizon::read($phrase);

        $this->assertSame($label, $horizon->label);
        $this->assertSame($isWeek, $horizon->isWeek);

        if ($day) {
            $this->assertSame($day, $horizon->day->toDateString());
        }
    }

    /**
     * @return array<string, array{0: ?string, 1: string, 2: bool, 3: ?string}>
     */
    public static function phrases(): array
    {
        return [
            // Nothing said is the week, which is what this always answered.
            'nothing at all' => [null, 'Sua semana', true, '2026-09-09'],
            'this week' => ['essa semana', 'Sua semana', true, '2026-09-09'],
            'this week, another word' => ['minha semana', 'Sua semana', true, '2026-09-09'],
            'next week' => ['semana que vem', 'Semana que vem', true, '2026-09-16'],
            'next week, another word' => ['próxima semana', 'Semana que vem', true, '2026-09-16'],
            'today' => ['hoje', 'Hoje — 09/09 (qua)', false, '2026-09-09'],
            'tomorrow' => ['amanhã', 'Amanhã — 10/09 (qui)', false, '2026-09-10'],
            'tomorrow, no accent' => ['amanha', 'Amanhã — 10/09 (qui)', false, '2026-09-10'],
            'a weekday' => ['quinta', 'Amanhã — 10/09 (qui)', false, '2026-09-10'],
            'a day of the month' => ['dia 20', '20/09 (dom)', false, '2026-09-20'],
            'a written date' => ['15/09', '15/09 (ter)', false, '2026-09-15'],
            // The fallback is the old behaviour, and the label says so out loud
            // rather than quietly answering a window nobody asked for.
            'nothing recognisable' => ['sei lá quando', 'Sua semana', true, '2026-09-09'],
            'punctuation and case' => ['AMANHÃ?', 'Amanhã — 10/09 (qui)', false, '2026-09-10'],
        ];
    }
}
