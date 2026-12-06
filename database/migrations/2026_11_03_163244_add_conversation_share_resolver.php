<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The door for a shared conversation link, and the eighth SECURITY DEFINER
 * function in this application — measured against the three rules in
 * AGENTS.md before it was opened, and copied from
 * `akop_organization_invite_organization_id`, the team join link's.
 *
 * **A policy genuinely blocks this read.** Whoever opens the link has no
 * tenant (no account at all) or another one (a member of a different
 * organization, a support agent inside a visit), so `conversation_shares`
 * returns nothing and a valid link would read as an invalid one.
 *
 * **It returns the narrowest fact that unblocks the caller**: the organization
 * id. The caller enters that tenant and reads the link — its expiry, its
 * revocation, its owner and its messages — through the ordinary policies from
 * there.
 *
 * **It answers for an expired or revoked link too.** Filtering here would be
 * SQL deciding policy; the state is read a line later, under RLS, by PHP.
 *
 * Created by the migrations user, which owns the tables — that ownership is
 * what bypasses RLS inside the function. `SET search_path` always, so a
 * relation planted on the caller's path cannot be what this resolves.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION akop_conversation_share_organization_id(p_token_hash text)
            RETURNS bigint
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT organization_id
                FROM conversation_shares
                WHERE token_hash = p_token_hash
                LIMIT 1;
            $$;
        SQL);
    }
};
