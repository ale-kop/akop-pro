<?php

namespace App\Support;

use App\Enums\MissingTenantAction;
use App\Exceptions\MissingTenantException;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Sets the current organization for the running process.
 *
 * Besides the binding the BelongsToOrganization global scope reads, it has to
 * set app.organization_id on PostgreSQL: the RLS policies evaluate that variable
 * both in USING (reads) and in WITH CHECK (inserts). Outside a request — in
 * jobs, for instance — nobody does that, and without it the queries see (and
 * write) no rows at all.
 */
class Tenancy
{
    /**
     * The tables deliberately left out of RLS, and therefore the ones a query
     * may legitimately reach with no organization entered.
     *
     * Declared once here because two things read it and they must not disagree:
     * `assertEntered()` below, which would otherwise refuse authentication (it
     * reads `users` before any tenant exists), and
     * `RowLevelSecurityTest::test_the_tables_outside_rls_are_the_ones_meant_to_be`,
     * which asserts the database still matches this list. The README says why
     * each one is here.
     */
    public const TABLES_OUTSIDE_RLS = [
        'scan_tallies',
        'superadmin_audit_log',
        'users',
        'whatsapp_onboardings',
        'whatsapp_service_counters',
    ];

    /**
     * What happens when a tenant table is queried with no organization entered.
     *
     * Set from `AppServiceProvider`. Defaults to `Ignore` so that anything
     * booting without that provider — a raw container in a script — behaves as
     * it did before the guard existed.
     */
    private static MissingTenantAction $onMissingTenant = MissingTenantAction::Ignore;

    /**
     * Tables already reported this process, under `Report`.
     *
     * The scope runs on *every* query, so a loop over a thousand rows with no
     * tenant would otherwise be a thousand identical reports — enough to make
     * the alert itself the outage. One per table is all the information there
     * is: the second occurrence says nothing the first did not.
     *
     * @var array<string, true>
     */
    private static array $reported = [];

    public static function use(?Organization $organization): void
    {
        static::setDatabaseTenant($organization?->id);

        app()->instance('currentOrganization', $organization);
    }

    /**
     * Enters the tenant from the id, without having the model at hand.
     *
     * The order here is the point: `organizations` is under RLS too, so loading
     * the organization before setting app.organization_id would return null.
     * Whoever only has the id (middleware from users.organization_id, the webhook
     * job from the waba_id) has to come through here.
     */
    public static function useId(?int $organizationId): void
    {
        static::setDatabaseTenant($organizationId);

        app()->instance(
            'currentOrganization',
            $organizationId ? Organization::find($organizationId) : null,
        );
    }

    /**
     * Runs the callback inside one organization and puts back whatever was
     * there before — including nothing.
     *
     * This is `Measured::as()` for the tenant, and it exists for the same two
     * reasons. The `finally` is the one everybody quotes: `set_config` is
     * session-scoped and does not roll back, so a tenant left behind on a
     * long-lived worker is inherited by the next job, which then reads and
     * writes into another company.
     *
     * The **restore** is the part a bare `try/finally { forget(); }` gets wrong,
     * and it has already cost something here. Entering a tenant nests in
     * practice: a job may run inline (`sync`, or a chained command), and on the
     * way out its own `finally` used to clear the tenant its caller was still
     * standing in — leaving the caller's remaining writes to be refused by the
     * policy, silently, after the salesperson had already been told the work was
     * on its way. See the comment this replaced in
     * `HandleAssistantCommand::run()`.
     *
     * The previous organization is put back as the **model**, not by id, because
     * `useId()` re-fetches it — restoring by id would pay a query on every exit
     * from a nested scope.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function runFor(?int $organizationId, callable $callback): mixed
    {
        $previous = static::current();

        static::useId($organizationId);

        try {
            return $callback();
        } finally {
            static::use($previous);
        }
    }

    /**
     * Reserves the next `organizations` id and enters that tenant right away.
     *
     * `organizations` is under RLS, so the row has to belong to the current
     * tenant already at INSERT time — and it *is* the tenant. Reserving the id
     * from the sequence before inserting solves it without loosening any policy;
     * see CreateOrganization. Returns null outside PostgreSQL (SQLite has neither
     * RLS nor the sequence), where the id comes from the INSERT itself.
     */
    public static function reserveOrganizationId(): ?int
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        $id = (int) DB::selectOne(
            "SELECT nextval(pg_get_serial_sequence('organizations', 'id')) AS id"
        )->id;

        static::setDatabaseTenant($id);

        return $id;
    }

    public static function current(): ?Organization
    {
        // bound() is false when the binding was registered with null — that is
        // how "no tenant" presents itself.
        return app()->bound('currentOrganization')
            ? app('currentOrganization')
            : null;
    }

    /**
     * Clears the current tenant — use it at the end of a job so context does not
     * leak into the next job on the same connection.
     */
    public static function forget(): void
    {
        static::use(null);
    }

    public static function onMissingTenant(MissingTenantAction $action): void
    {
        static::$onMissingTenant = $action;
        static::$reported = [];
    }

    public static function missingTenantAction(): MissingTenantAction
    {
        return static::$onMissingTenant;
    }

    /**
     * Refuses a query on a tenant table when no organization has been entered.
     *
     * Called from the `organization` global scope, which is what makes the
     * escape hatch the one already in use across this codebase: a read that is
     * global on purpose drops the scope by name
     * (`withoutGlobalScope('organization')`) and never arrives here. There is
     * deliberately no second way to opt out — two of them and the next author
     * picks the one that means "silence this", rather than the one that means
     * "this read is global".
     *
     * Under `Report` the query is left to run: RLS still filters it to nothing,
     * so production behaves exactly as it did before the guard existed and the
     * only difference is that somebody now knows.
     */
    public static function assertEntered(string $table): void
    {
        if (static::$onMissingTenant === MissingTenantAction::Ignore || static::current() !== null) {
            return;
        }

        if (in_array($table, static::TABLES_OUTSIDE_RLS, true)) {
            return;
        }

        if (static::$onMissingTenant === MissingTenantAction::Throw) {
            throw MissingTenantException::forTable($table);
        }

        if (! isset(static::$reported[$table])) {
            static::$reported[$table] = true;

            report(MissingTenantException::forTable($table));
        }
    }

    private static function setDatabaseTenant(?int $organizationId): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Always writes, including with no organization: set_config is
        // session-scoped, and persistent connections (queue worker, next request
        // in the same process) would inherit the previous tenant. An empty string
        // matches organization_id::text in no policy → nothing gets through.
        DB::statement(
            "SELECT set_config('app.organization_id', ?, false)",
            [(string) ($organizationId ?? '')]
        );
    }
}
