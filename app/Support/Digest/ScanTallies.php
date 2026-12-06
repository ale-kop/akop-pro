<?php

namespace App\Support\Digest;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The conversation scan's "proposed vs kept", one row per day, model and effort.
 *
 * It replaced a log line. A log is a poor source for a report: a `LOG_LEVEL`
 * raised to `warning` turns it into a quiet zero, and nobody reads the server's
 * files on a schedule. The weekly digest reads this instead.
 *
 * `scan_tallies` is outside RLS (the migration says why) and holds no tenant
 * data, so it is read and written as a plain table, with no tenant entered.
 */
class ScanTallies
{
    /** The lists the scan answers, in the order the digest prints them. */
    public const LISTS = ['pending', 'promises', 'highlights'];

    /**
     * Adds one scan to today's row for this model and effort.
     *
     * One statement, so two scans finishing at once both count — the shape
     * `ServiceAllowance::consume()` uses for the same reason. The clock is
     * PHP's and bound, for the reason AGENTS.md's Dates section gives.
     *
     * @param  array<string, array{proposed: int, kept: int}|null>  $counts  keyed by list; highlights null for a colleague thread
     */
    public function record(string $model, ?string $effort, array $counts): void
    {
        $customer = isset($counts['highlights']);
        $value = fn (string $list, string $which): int => (int) ($counts[$list][$which] ?? 0);
        $stamp = now()->format('Y-m-d H:i:s');

        DB::statement(
            'INSERT INTO scan_tallies (
                day, model, effort, scans, customer_scans,
                pending_proposed, pending_kept, promises_proposed, promises_kept,
                highlights_proposed, highlights_kept, created_at, updated_at
             ) VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (day, model, effort) DO UPDATE SET
                scans = scan_tallies.scans + 1,
                customer_scans = scan_tallies.customer_scans + EXCLUDED.customer_scans,
                pending_proposed = scan_tallies.pending_proposed + EXCLUDED.pending_proposed,
                pending_kept = scan_tallies.pending_kept + EXCLUDED.pending_kept,
                promises_proposed = scan_tallies.promises_proposed + EXCLUDED.promises_proposed,
                promises_kept = scan_tallies.promises_kept + EXCLUDED.promises_kept,
                highlights_proposed = scan_tallies.highlights_proposed + EXCLUDED.highlights_proposed,
                highlights_kept = scan_tallies.highlights_kept + EXCLUDED.highlights_kept,
                updated_at = EXCLUDED.updated_at',
            [
                now()->toDateString(), $model, (string) $effort, $customer ? 1 : 0,
                $value('pending', 'proposed'), $value('pending', 'kept'),
                $value('promises', 'proposed'), $value('promises', 'kept'),
                $value('highlights', 'proposed'), $value('highlights', 'kept'),
                $stamp, $stamp,
            ],
        );
    }

    /**
     * The whole days in `[$from, $to)`, summed per model and effort.
     *
     * Whole days because that is all a per-day row can answer: the digest asks
     * for the seven days before the day it is sent, Monday to Sunday.
     *
     * @return Collection<int, ScanTally>
     */
    public function between(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return DB::table('scan_tallies')
            ->where('day', '>=', $from->toDateString())
            ->where('day', '<', $to->toDateString())
            ->groupBy('model', 'effort')
            ->orderBy('model')
            ->orderBy('effort')
            ->selectRaw('model, effort, sum(scans) AS scans, sum(customer_scans) AS customer_scans')
            ->selectRaw(collect(self::LISTS)
                ->flatMap(fn (string $list) => ["sum({$list}_proposed) AS {$list}_proposed", "sum({$list}_kept) AS {$list}_kept"])
                ->implode(', '))
            ->get()
            ->map(fn (object $row) => new ScanTally(
                model: $row->model,
                effort: $row->effort === '' ? null : $row->effort,
                scans: (int) $row->scans,
                customerScans: (int) $row->customer_scans,
                proposed: collect(self::LISTS)->mapWithKeys(fn ($list) => [$list => (int) $row->{"{$list}_proposed"}])->all(),
                kept: collect(self::LISTS)->mapWithKeys(fn ($list) => [$list => (int) $row->{"{$list}_kept"}])->all(),
            ));
    }
}
