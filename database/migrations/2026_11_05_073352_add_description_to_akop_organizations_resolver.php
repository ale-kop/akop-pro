<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The support console's directory also says what each organization does.
 *
 * `business_description` is the organization's own account of what it sells —
 * a sentence about the business, written on its settings screen, not a record
 * about any customer, salesperson or message. Telling apart "Padaria do Zé"
 * from a dozen look-alike names is what a support agent needs before choosing
 * which one to enter, and entering is still the only way to see a record.
 *
 * Dropped and created rather than replaced: the return type changes, and
 * PostgreSQL refuses `CREATE OR REPLACE` for that ("cannot change return type
 * of existing function").
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS akop_organizations()');

        DB::statement(<<<'SQL'
            CREATE FUNCTION akop_organizations()
            RETURNS TABLE (
                id bigint,
                name text,
                business_description text,
                created_at timestamp
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT o.id, o.name::text, o.business_description::text, o.created_at::timestamp
                FROM organizations o
                WHERE o.deleted_at IS NULL;
            $$;
        SQL);
    }
};
