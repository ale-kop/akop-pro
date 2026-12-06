<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Meta's webhook is public and arrives with no organization: the only
 * identifier is the waba_id in entry.id. Finding the organization requires
 * reading whatsapp_accounts before app.organization_id exists — and RLS
 * (correctly) returns zero rows in that situation, which would make the worker
 * discard real events.
 *
 * Instead of loosening the policy, a single SECURITY DEFINER function is exposed
 * that returns only the organization_id for a waba_id. No token, no customer
 * data: the worker uses that id to call Tenancy::use() and, from then on, every
 * read and write goes through RLS normally.
 *
 * The function has to be created by the migrations user (owner of the tables, as
 * per the README) — it is the owner's ownership that bypasses RLS inside it.
 */
return new class extends Migration
{
    public function up(): void
    {

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION whatsapp_account_organization_id(p_waba_id text)
            RETURNS bigint
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT organization_id
                FROM whatsapp_accounts
                WHERE waba_id = p_waba_id
                ORDER BY id
                LIMIT 1;
            $$;
        SQL);
    }
};
