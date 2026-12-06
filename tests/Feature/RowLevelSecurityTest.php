<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Per-organization isolation has two layers: the `BelongsToOrganization` global
 * scope (PHP) and the RLS policies (PostgreSQL). Every other test exercises the
 * first one in passing; this class exists for the second, which is the one that
 * still holds when someone writes `withoutGlobalScopes()`, `DB::table()` or
 * forgets a scope.
 */
class RowLevelSecurityTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * The most important test in the file: a superuser and the table owner
     * bypass the policies silently. If the suite went back to running as the dev
     * user, everything here would stay green while testing absolutely nothing.
     */
    public function test_the_suite_runs_with_a_role_the_policies_actually_apply_to(): void
    {
        $role = DB::selectOne(
            'SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user'
        );

        $this->assertFalse($role->rolsuper, 'Test user is a superuser: RLS would not be assessed.');
        $this->assertFalse($role->rolbypassrls, 'Test user has BYPASSRLS.');

        $owner = DB::selectOne("SELECT pg_get_userbyid(relowner) = current_user AS is_owner FROM pg_class WHERE relname = 'customers'");

        $this->assertFalse($owner->is_owner, 'Test user is owner of the tables: the owner is not filtered by the policies.');
    }

    public function test_the_policies_exist_on_every_tenant_table(): void
    {
        $tables = [
            'agenda_entries', 'assistant_messages', 'companies', 'conversation_highlights', 'conversation_insights',
            'conversation_shares', 'customers',
            'deal_stages', 'deals', 'follow_up_answers', 'interactions', 'media', 'notice_sends',
            'organization_invites',
            'organizations',
            'usage_events',
            'whatsapp_accounts', 'whatsapp_linked_device_events', 'whatsapp_linked_devices',
            'whatsapp_numbers', 'whatsapp_signup_sessions',
        ];

        $covered = DB::table('pg_policies')
            ->where('policyname', 'tenant_isolation')
            ->whereIn('tablename', $tables)
            ->pluck('tablename')
            ->all();

        sort($covered);

        $this->assertSame($tables, $covered);
    }

    /**
     * The exclusions, stated rather than left to be inferred from absence.
     *
     * A missing row in `pg_policies` looks identical whether somebody forgot or
     * decided, and the test above only compares the tables it already lists —
     * so a new table with no policy slips past it in silence. This names the
     * five that are outside on purpose and says why, which also means adding a
     * sixth is a deliberate edit here rather than an omission nobody sees.
     *
     * - `scan_tallies` — AKOP Pro's own measurement of a model, read by the
     *   weekly digest across every organization. It holds a day, a model name,
     *   an effort and counts — no tenant data, and no `organization_id`.
     * - `users` — the full study is in the README, under "Why `users` is left
     *   out". A webhook resolves a salesperson from a bare phone number before
     *   any organization is known.
     * - `superadmin_audit_log` — AKOP Pro's own record, not the tenant's. One
     *   the entered organization could filter would vanish exactly when it
     *   matters.
     * - `whatsapp_onboardings` — a sign-up in progress predates the
     *   organization it will create, so there is no tenant to scope it to. A
     *   nullable `organization_id` under a policy would be invisible to the
     *   process writing it, and the sign-up would fail by reading its own state
     *   back as absent.
     * - `whatsapp_service_counters` — Meta's free-message allowance is per
     *   business phone number, and AKOP Pro's assistant answers every
     *   organization from one. Under a policy each organization would count
     *   only its own messages and be granted a fresh allowance. It holds a
     *   number id, a month and a count — no tenant data.
     */
    /**
     * Read from `Tenancy` rather than restated here: the same list decides
     * which tables `Tenancy::assertEntered()` lets through with no organization
     * entered, and a copy that drifted would either refuse authentication
     * (`users`) or quietly stop guarding a table that gained a policy.
     */
    public function test_the_tables_outside_rls_are_the_ones_meant_to_be(): void
    {
        $deliberate = Tenancy::TABLES_OUTSIDE_RLS;

        $policied = DB::table('pg_policies')
            ->where('policyname', 'tenant_isolation')
            ->whereIn('tablename', $deliberate)
            ->pluck('tablename')
            ->all();

        $this->assertSame(
            [],
            $policied,
            'A table documented as deliberately outside RLS has gained a tenant_isolation policy.',
        );
    }

    /**
     * A `SECURITY DEFINER` function runs as its owner, who bypasses every policy
     * — so each one is a hole cut in RLS on purpose, and the set of them is the
     * list of ways past the tenant boundary. It belongs in a test for the same
     * reason the policy list does: nothing else notices a new one.
     *
     * **What makes this different from a stray table is that `migrate:fresh`
     * does not drop functions.** `db:wipe` drops tables, views and types;
     * routines survive. A function removed from a migration therefore lingers in
     * every database that ran the old version, and rebuilding from scratch does
     * not reveal it. This test is how it gets revealed — it found
     * `akop_usage_by_feature` and `akop_usage_by_organization`, the support
     * console's first shape, still installed and called by nothing.
     */
    public function test_the_security_definer_functions_are_the_ones_meant_to_be(): void
    {
        $sanctioned = [
            'akop_conversation_share_organization_id',
            'akop_organization_invite_organization_id',
            'akop_organizations',
            'akop_usage_totals',
            'whatsapp_account_organization_id',
            'whatsapp_accounts_expiring_before',
            'whatsapp_number_organization_id',
            'whatsapp_numbers_silent_since',
        ];

        $this->assertSame($sanctioned, $this->securityDefinerFunctions()->pluck('proname')->all());
    }

    /**
     * Two properties every one of them has to carry, and neither fails visibly.
     *
     * Without `SET search_path`, the function resolves unqualified names against
     * the *caller's* path — so anybody able to create a schema ahead of `public`
     * chooses what the definer's privileges get pointed at. And a function owned
     * by the application user runs as the application user, which the policies
     * apply to: it would return the caller's own rows and read as an empty
     * database rather than as a broken door. That happens whenever the migration
     * is run on the default connection instead of the owner's.
     */
    public function test_every_security_definer_function_pins_its_path_and_is_owned_by_the_migrator(): void
    {
        $applicationUser = DB::selectOne('SELECT current_user AS name')->name;

        foreach ($this->securityDefinerFunctions() as $function) {
            $this->assertStringContainsString(
                'search_path=public, pg_temp',
                (string) $function->proconfig,
                "{$function->proname} does not pin its search_path.",
            );

            $this->assertNotSame(
                $applicationUser,
                $function->owner,
                "{$function->proname} is owned by the application user, so SECURITY DEFINER buys it nothing "
                .'— the policies apply to it exactly as they do to the caller. Run the migration on '
                .'the owner connection.',
            );
        }
    }

    /**
     * @return Collection<int, object>
     */
    private function securityDefinerFunctions(): Collection
    {
        return collect(DB::select(<<<'SQL'
            SELECT p.proname,
                   array_to_string(p.proconfig, ',') AS proconfig,
                   pg_get_userbyid(p.proowner) AS owner
            FROM pg_proc p
            JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'public' AND p.prosecdef
            ORDER BY p.proname
        SQL));
    }

    public function test_nothing_is_visible_without_a_tenant(): void
    {
        $organization = Organization::factory()->create();
        $this->customer();

        Tenancy::forget();

        // Not even outside Eloquent: the policy belongs to the database, not the model.
        $this->assertSame(0, Customer::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertNull(Organization::withoutGlobalScopes()->find($organization->id));
    }

    public function test_another_organization_is_unreachable_even_without_the_global_scope(): void
    {
        Organization::factory()->create();
        $customer = $this->customer();

        Tenancy::use(Organization::factory()->create());

        $this->assertNull(Customer::withoutGlobalScopes()->find($customer->id));
        $this->assertSame(0, DB::table('customers')->count());
    }

    public function test_it_refuses_to_write_a_row_into_another_organization(): void
    {
        $other = Organization::factory()->create();

        Tenancy::use(Organization::factory()->create());

        // The global scope only fills organization_id when it comes in empty —
        // forcing it is how we simulate the bug the policy has to catch.
        try {
            $this->customer(['organization_id' => $other->id]);
        } catch (QueryException $e) {
            // What refused must be the policy, not a NOT NULL or an FK.
            $this->assertStringContainsString('row-level security policy', $e->getMessage());

            return;
        }

        $this->fail('A policy deixou gravar numa organização que não é a corrente.');
    }

    /**
     * The counterpart: Meta's webhook arrives with no organization, and the
     * SECURITY DEFINER function is the only authorized way through the policy. If
     * it loses the table owner's ownership, every WhatsApp event is discarded
     * silently.
     */
    public function test_the_webhook_resolver_sees_through_the_policy(): void
    {
        $organization = Organization::factory()->create();

        WhatsappAccount::create([
            'waba_id' => 'WABA-1',
            'access_token' => 'token',
        ]);

        Tenancy::forget();

        $this->assertSame(
            $organization->id,
            WhatsappAccount::organizationIdForWaba('WABA-1'),
        );
    }

    /**
     * `users` is outside RLS on purpose — the study behind the decision is in
     * the README, under "Why `users` is left out". The three tests below pin its
     * premises: if any of them stops holding, the decision has to be remade.
     *
     * Premise 1: under a tenant, the global scope isolates `users` the way it
     * would isolate any table with a policy.
     */
    public function test_users_of_another_organization_are_invisible_under_a_tenant(): void
    {
        $stranger = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        Tenancy::use(Organization::factory()->create());

        $this->assertNull(User::find($stranger->id));
        $this->assertSame(0, User::count());
    }

    /**
     * Premise 2: this is what prevents the policy from existing. Authentication
     * reads `users` before there is an organization — the organization comes from
     * the user — and a tenant policy would return zero rows exactly here, locking
     * everyone out.
     */
    public function test_authentication_reads_users_before_any_tenant_exists(): void
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'password' => 'senha-de-teste',
        ]);

        Tenancy::forget();

        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'senha-de-teste']));
    }

    /**
     * `created_by` is NOT NULL and there is no Customer factory; the user comes
     * from the current organization, which is what the real flow does.
     */
    private function customer(array $attributes = []): Customer
    {
        return Customer::create($attributes + [
            'name' => 'Maria Souza',
            'created_by' => User::factory()->create([
                'organization_id' => $attributes['organization_id'] ?? Tenancy::current()->id,
            ])->id,
        ]);
    }
}
