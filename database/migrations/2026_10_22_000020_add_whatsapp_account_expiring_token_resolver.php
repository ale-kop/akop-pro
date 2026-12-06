<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The scheduled command that watches token expiry runs outside any request:
 * there is no current organization, and RLS (correctly) returns zero rows in
 * that situation — the watch would pass green exactly when an account is
 * expiring.
 *
 * Same design as whatsapp_account_organization_id: a SECURITY DEFINER function
 * exposing only the minimum — organization, waba_id and the expiry date. No
 * token, no customer data. With the id in hand, the command enters the tenant
 * and reads the rest under the policy, like the whole rest of the app.
 */
return new class extends Migration
{
    public function up(): void
    {

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION whatsapp_accounts_expiring_before(p_limit timestamp)
            RETURNS TABLE (organization_id bigint, waba_id text, token_expires_at timestamp)
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT organization_id, waba_id::text, token_expires_at::timestamp
                FROM whatsapp_accounts
                WHERE token_expires_at IS NOT NULL
                  AND token_expires_at <= p_limit
                ORDER BY token_expires_at;
            $$;
        SQL);
    }
};
