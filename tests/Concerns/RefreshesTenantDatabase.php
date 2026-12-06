<?php

namespace Tests\Concerns;

use App\Support\TenantDatabase;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

/**
 * `LazilyRefreshDatabase` with the two database users RLS requires.
 *
 * The suite's default connection is the application user's — not a superuser,
 * not the owner of anything — so the tenant policies apply to it exactly as they
 * do in production. But migrating requires the table owner: the `migrate:fresh`
 * from here goes through the `pgsql_migrations` connection, and the SECURITY
 * DEFINER functions are born with the right ownership as a bonus.
 *
 * On tenant leakage between tests: `set_config('app.organization_id')` is
 * session-scoped and does not roll back, but `RefreshDatabase` disconnects the
 * connection at the end of each test — new session, clean variable, every test
 * starts with no organization (and therefore seeing no rows at all).
 */
trait RefreshesTenantDatabase
{
    use LazilyRefreshDatabase {
        migrateFreshUsing as baseMigrateFreshUsing;
        migrateDatabases as baseMigrateDatabases;
    }

    protected function migrateFreshUsing(): array
    {
        return array_merge($this->baseMigrateFreshUsing(), [
            '--database' => TenantDatabase::OWNER_CONNECTION,
        ]);
    }

    /**
     * Every `migrate:fresh` drops and recreates the tables, and the GRANT dies
     * with them — a privilege in PostgreSQL is per object, not per name. Without
     * this the application user hits "permission denied" before any policy.
     *
     * Shared with `akop:setup`, which needs exactly the same two steps in the
     * same order. Kept in one place because the failure it prevents is
     * indistinguishable from a broken policy, so a copy that drifted would be
     * debugged as an RLS problem.
     */
    protected function migrateDatabases(): void
    {
        // Routines survive `migrate:fresh`; see `TenantDatabase::dropRoutines()`.
        TenantDatabase::dropRoutines();

        $this->baseMigrateDatabases();

        TenantDatabase::grantApplicationUserPrivileges();
    }
}
