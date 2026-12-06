<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `akop_usage_totals` learns about currency.
 *
 * A sum across rows in two currencies is a number in neither, so the grouping
 * gains the column and the function never adds reais to dollars. The rule from
 * the migration that created it holds: SQL aggregates, PHP interprets — nothing
 * here converts or labels anything.
 *
 * It is dropped and created rather than `CREATE OR REPLACE`d because the
 * result type changed, and PostgreSQL refuses to replace a function with a
 * different return shape. The new one is created by the same owner with the
 * same `SECURITY DEFINER` and pinned `search_path`; the set of such functions
 * is asserted by `RowLevelSecurityTest` and does not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS akop_usage_totals(timestamp, timestamp)');

        DB::statement(<<<'SQL'
            CREATE FUNCTION akop_usage_totals(
                p_from timestamp,
                p_to timestamp
            )
            RETURNS TABLE (
                organization_id bigint,
                payer text,
                feature text,
                currency text,
                events bigint,
                cost_micros bigint,
                unpriced bigint
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT
                    e.organization_id,
                    e.payer::text,
                    e.feature::text,
                    e.currency::text,
                    count(*),
                    sum(e.cost_micros)::bigint,
                    count(*) FILTER (WHERE e.cost_micros IS NULL)
                FROM usage_events e
                -- Half-open on purpose, as before: an event at 23:59:59.4 on the
                -- last day belongs to the month.
                WHERE e.occurred_at >= p_from
                  AND e.occurred_at < p_to
                GROUP BY 1, 2, 3, 4;
            $$;
        SQL);
    }
};
