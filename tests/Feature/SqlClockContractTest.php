<?php

namespace Tests\Feature;

use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Raw SQL in application code never reads the database's clock.
 *
 * Every `timestamp` column here is naive and written in `app.timezone`, so the
 * only clock that means the same thing as the column is PHP's `now()`. Postgres
 * `now()` follows the session's `TimeZone` instead, and ignores `travelTo()`
 * entirely — which is how `AskDealClosing` turned `DealClosingTest` into a time
 * bomb: green while real time stayed near the frozen date, red every day after.
 *
 * The scan reads string tokens only, so PHP's own `now()` calls and comments
 * are never mistaken for SQL. Migrations are outside `app/` and outside this
 * rule: a `DEFAULT now()` runs on the server's clock by design.
 */
class SqlClockContractTest extends TestCase
{
    private const DATABASE_CLOCK = '/\bnow\s*\(\s*\)|\bcurrent_(timestamp|date|time)\b|\blocaltime(stamp)?\b|\b(clock|statement|transaction)_timestamp\s*\(/i';

    public function test_no_string_in_app_reads_the_database_clock(): void
    {
        $offenders = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            foreach ($this->strings($file) as [$line, $text]) {
                if (preg_match(self::DATABASE_CLOCK, $text)) {
                    $offenders[] = "{$file->getRelativePathname()}:{$line}";
                }
            }
        }

        $this->assertSame([], $offenders, 'Bind PHP\'s now() instead of reading the database clock — see "Dates & timezone" in AGENTS.md.');
    }

    public function test_it_catches_the_shape_that_shipped(): void
    {
        $this->assertMatchesRegularExpression(
            self::DATABASE_CLOCK,
            "deals.stage_entered_at < now() - (deal_stages.stale_after_days || ' days')::interval",
        );
        $this->assertDoesNotMatchRegularExpression(
            self::DATABASE_CLOCK,
            "deals.stage_entered_at < ?::timestamp - (deal_stages.stale_after_days || ' days')::interval",
        );
    }

    /**
     * @return iterable<array{0: int, 1: string}>
     */
    private function strings(SplFileInfo $file): iterable
    {
        foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                yield [$token[2], $token[1]];
            }
        }
    }
}
