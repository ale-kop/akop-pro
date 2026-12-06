<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Same role as whatsapp_accounts_expiring_before, for silence instead of
 * expiry: CheckWhatsAppTokens runs outside any request, so RLS (correctly)
 * returns zero rows for a plain query — this SECURITY DEFINER function is
 * what lets the scheduler sweep every organization's numbers with no tenant
 * set. It exposes only the minimum needed to warn and to enter the tenant
 * afterwards — no token, no customer or message data.
 */
return new class extends Migration
{
    public function up(): void
    {

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION whatsapp_numbers_silent_since(p_since timestamp)
            RETURNS TABLE (organization_id bigint, phone_number_id text, display_phone_number text, last_event_at timestamp)
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT organization_id, phone_number_id::text, display_phone_number::text, last_event_at::timestamp
                FROM whatsapp_numbers
                WHERE last_event_at IS NOT NULL
                  AND last_event_at <= p_since
                ORDER BY last_event_at;
            $$;
        SQL);
    }
};
