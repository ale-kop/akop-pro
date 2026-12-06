<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The two database users RLS is built on, and the one chore that keeps tripping
 * people up.
 *
 * `pgsql` is the **application** user: not a superuser and not the owner of
 * anything, so the tenant policies apply to it exactly as they do in production.
 * That is the whole point — a connection that owned the tables would silently
 * bypass every policy and the isolation would be untested.
 *
 * The cost is that the application user cannot migrate: `migrate:fresh` has to
 * run as the owner (`pgsql_migrations`), which is also what gives the SECURITY
 * DEFINER functions the right ownership. Run it on the default connection and it
 * fails at the very first statement with "must be owner of table".
 *
 * And then the part with no error message at all until much later: **a GRANT in
 * PostgreSQL is per object, not per name.** Dropping the tables drops the
 * privileges with them, so every `migrate:fresh` leaves the application user
 * unable to read its own database — "permission denied", before any policy is
 * even consulted. Reissuing them is not a detail of the test harness; it is half
 * of what "the database is ready" means here.
 */
class TenantDatabase
{
    public const OWNER_CONNECTION = 'pgsql_migrations';

    /**
     * Drops every function `migrate:fresh` would leave behind.
     *
     * `db:wipe` drops tables, views and types and **not routines**, so a
     * function survives a rebuild — and when a later migration changes its
     * return type, the earlier migration's `CREATE OR REPLACE` fails against the
     * survivor with "cannot change return type of existing function". That is
     * what `akop_usage_totals` did when it gained a `currency` column, and it
     * reads as a broken migration rather than as a stale database.
     *
     * Run it before `migrate:fresh`, never after: it needs the owner, and it
     * leaves extension-owned functions alone. Production never runs a fresh
     * migration, so nothing here touches it.
     */
    public static function dropRoutines(): void
    {
        $connection = DB::connection(static::OWNER_CONNECTION);

        $signatures = $connection->select(<<<'SQL'
            SELECT p.oid::regprocedure::text AS signature
            FROM pg_proc p
            JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'public'
              AND p.prokind = 'f'
              AND NOT EXISTS (
                  SELECT 1 FROM pg_depend d WHERE d.objid = p.oid AND d.deptype = 'e'
              )
        SQL);

        foreach ($signatures as $row) {
            $connection->statement("DROP FUNCTION {$row->signature} CASCADE");
        }
    }

    /**
     * Hands the application user back what dropping the tables took away.
     */
    public static function grantApplicationUserPrivileges(): void
    {
        $user = static::applicationUser();

        $connection = DB::connection(static::OWNER_CONNECTION);

        $connection->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$user}");
        $connection->statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$user}");
    }

    /**
     * GRANT does not accept a bound identifier, so the name is interpolated —
     * the whitelist is what keeps an arbitrary config value out of the SQL.
     */
    public static function applicationUser(): string
    {
        $user = (string) config('database.connections.pgsql.username');

        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $user)) {
            throw new RuntimeException("Invalid database user: [{$user}].");
        }

        return $user;
    }
}
