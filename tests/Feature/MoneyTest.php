<?php

namespace Tests\Feature;

use App\Support\Assistant\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The parser behind "por quanto?".
 *
 * A wrong number here looks exactly like a right one on a dashboard, which is
 * why the shapes are enumerated rather than trusted to a regex nobody reads.
 * Anything it cannot be certain of answers null, and null is what sends the
 * message back to the ordinary assistant flow — where the salesperson gets
 * whatever they actually asked for.
 */
class MoneyTest extends TestCase
{
    /**
     * @param  ?int  $cents  what should land in `deals.value_cents`
     */
    #[DataProvider('amounts')]
    public function test_it_reads_what_a_salesperson_types(string $typed, ?int $cents): void
    {
        $this->assertSame($cents, Money::parse($typed));
    }

    /**
     * @return array<string, array{0: string, 1: ?int}>
     */
    public static function amounts(): array
    {
        return [
            'bare digits' => ['12000', 1_200_000],
            'thousands separated' => ['12.000', 1_200_000],
            'with currency' => ['R$ 12.000', 1_200_000],
            'with cents' => ['R$ 12.000,50', 1_200_050],
            'a dot decimal, phone keyboard' => ['12.50', 1250],
            'spelled thousands' => ['12 mil', 1_200_000],
            'fractional thousands' => ['12,5 mil', 1_250_000],
            'reais spelled out' => ['9000 reais', 900_000],

            // Everything below is a message that is not an amount. Each one
            // falls through to the assistant rather than becoming a value.
            'a sentence' => ['fechou por uns 12 mil eu acho', null],
            'a range' => ['de 8 a 12 mil', null],
            'nothing' => ['', null],
            'a word' => ['não sei', null],
            'zero' => ['0', null],
            'an installment plan' => ['3x de 4000', null],
            'a customer name' => ['Marcos', null],
        ];
    }
}
