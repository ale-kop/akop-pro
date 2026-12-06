<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The two reads the support console cannot do any other way.
 *
 * `usage_events` and `organizations` are both under RLS, so a query asking
 * "what did every organization cost this month" returns exactly one
 * organization — whichever tenant the reader is in — and returns it without
 * complaining. That is the policy working, so the answer is not to loosen it:
 * it is the same SECURITY DEFINER door the WhatsApp webhook already uses,
 * opened for two specific facts.
 *
 * **These functions are deliberately as thin as the resolvers beside them, and
 * that is a rule rather than a preference.** Anything the report *does* with
 * these rows — splitting the two payers, totalling each, counting members,
 * ordering by spend, naming a feature in Portuguese — lives in
 * `App\Services\SupportConsoleService`, in PHP.
 *
 * Two reasons, and the second is the one that decides it:
 *
 * 1. A function that pivots and labels is business logic in a language with no
 *    tests, no types and no way to be read alongside the screen it feeds.
 * 2. **A migration is write-once.** A report is not. With the shape of the
 *    console encoded here, moving a column means a new migration with a
 *    `CREATE OR REPLACE`, forever — a schema change to edit a heading.
 *
 * So the line is: SQL aggregates, PHP interprets. And a SECURITY DEFINER
 * function exists **only where a policy actually blocks the read** — the
 * console's members-per-organization count is done in plain Eloquent, because
 * `users` is deliberately outside RLS (see the README) and needs no door.
 *
 * What comes back is only ever an aggregate: counts, sums, and an
 * organization's name. No customer, no salesperson, no message, no token. A
 * superadmin who needs to see a record still enters that organization, where
 * the ordinary policies apply to them as to anybody else.
 */
return new class extends Migration
{
    public function up(): void
    {

        // The tenant directory: who exists, and nothing about them.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION akop_organizations()
            RETURNS TABLE (
                id bigint,
                name text,
                created_at timestamp
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT o.id, o.name::text, o.created_at::timestamp
                FROM organizations o
                WHERE o.deleted_at IS NULL;
            $$;
        SQL);

        /*
         * The fact table behind every figure on the console, grouped as finely
         * as any screen needs it — by organization, by payer, by feature.
         *
         * Grouping is here and not in PHP because it is the one thing SQL is
         * for: it turns however many million rows into a couple of dozen. What
         * it stops short of is any decision about *what the numbers mean*.
         *
         * `sum(cost_micros)` is deliberately not coalesced to zero. NULL means
         * every event in the group was unpriced, which has to reach the screen
         * as "unknown" rather than as "free", and `unpriced` beside it says how
         * many rows that verdict rests on.
         */
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION akop_usage_totals(
                p_from timestamp,
                p_to timestamp
            )
            RETURNS TABLE (
                organization_id bigint,
                payer text,
                feature text,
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
                    count(*),
                    sum(e.cost_micros)::bigint,
                    count(*) FILTER (WHERE e.cost_micros IS NULL)
                FROM usage_events e
                -- Half-open on purpose: an event at 23:59:59.4 on the last day
                -- belongs to the month, and an inclusive upper bound of
                -- 23:59:59 drops it. One row a month, and nobody ever finds
                -- the cause.
                WHERE e.occurred_at >= p_from
                  AND e.occurred_at < p_to
                GROUP BY 1, 2, 3;
            $$;
        SQL);
    }
};
