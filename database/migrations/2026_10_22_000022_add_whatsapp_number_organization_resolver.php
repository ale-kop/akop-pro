<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Same role as whatsapp_account_organization_id, for numbers.
 *
 * `phone_number_id` is unique across the whole database, but whoever connects
 * sees only their own organization: without this function, a number already
 * connected by another tenant would be invisible to the check and would surface
 * as a raw unique-violation error on screen — or, worse, as an attempt to
 * repoint the number at the wrong tenant.
 *
 * It exposes only the organization_id. Token and customer data remain entirely
 * under the RLS policy.
 */
return new class extends Migration
{
    public function up(): void
    {

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION whatsapp_number_organization_id(p_phone_number_id text)
            RETURNS bigint
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT organization_id
                FROM whatsapp_numbers
                WHERE phone_number_id = p_phone_number_id
                LIMIT 1;
            $$;
        SQL);
    }
};
