<?php

namespace Tests\Feature;

use App\Support\Usage\Money;
use Tests\TestCase;

/**
 * Money on screen, in two currencies that are never converted.
 */
class UsageMoneyTest extends TestCase
{
    public function test_each_currency_is_written_with_its_own_symbol(): void
    {
        $this->assertSame('US$ 0,0310', Money::format('USD', 31_000));
        $this->assertSame('R$ 0,0350', Money::format('BRL', 35_000));
        $this->assertSame('R$ 12,40', Money::format('BRL', 12_400_000));
    }

    public function test_precision_follows_the_number_in_either_currency(): void
    {
        $this->assertSame('R$ 0,0015', Money::format('BRL', 1_500));
        $this->assertSame('R$ 0,00', Money::format('BRL', 0));
    }

    public function test_unpriced_is_a_dash_and_not_a_zero(): void
    {
        $this->assertSame('—', Money::format('BRL', null));
    }

    public function test_a_payer_with_both_currencies_lists_dollars_first(): void
    {
        $this->assertSame(
            'US$ 0,0310 · R$ 0,0350',
            Money::each(['BRL' => 35_000, 'USD' => 31_000]),
        );
    }

    public function test_no_spend_reads_as_a_zero_dollar_amount_as_it_always_did(): void
    {
        $this->assertSame('US$ 0,00', Money::each([]));
    }

    /**
     * The only addition there is: within a currency, never across.
     */
    public function test_amounts_are_summed_within_a_currency_and_never_across(): void
    {
        $sum = Money::sumByCurrency([
            ['USD' => 31_000, 'BRL' => 35_000],
            ['USD' => 9_000],
            ['BRL' => 5_000],
        ]);

        $this->assertSame(['USD' => 40_000, 'BRL' => 40_000], $sum);
    }
}
