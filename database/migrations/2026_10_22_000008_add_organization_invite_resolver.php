<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The door for the join link, and the seventh SECURITY DEFINER function in this
 * application — measured against the three rules in AGENTS.md before it was
 * opened.
 *
 * **A policy genuinely blocks this read.** Someone opening `/entrar/{code}` is
 * a stranger with no session, and someone sending `ENTRAR <code>` to AKOP Pro's
 * WhatsApp is a handset we have never seen. Neither has an organization, so
 * `app.organization_id` is empty and `organization_invites` returns nothing —
 * the failure being the silent kind, where a valid link reads as an invalid one.
 *
 * **It returns the narrowest fact that unblocks the caller**: the organization
 * id, an opaque bigint. Not the row, not the name, not the member count. The
 * caller enters that tenant with `Tenancy::useId()` and reads the invite
 * through the ordinary policy from there — so everything after this line is
 * filtered exactly as it is for anybody else.
 *
 * **It answers for a revoked code too, and that is deliberate.** Filtering here
 * would be SQL deciding policy, which is the rule about SQL aggregating while
 * PHP interprets. It also costs nothing: the caller already holds the code, so
 * an id tells them nothing new — while the state, read under RLS a line later,
 * is what turns "invalid link" into "this link was replaced, ask for the new
 * one". A person who mistypes one character and a person holding a revoked
 * link have very different problems and should not get the same sentence.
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
            CREATE OR REPLACE FUNCTION akop_organization_invite_organization_id(p_code text)
            RETURNS bigint
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT organization_id
                FROM organization_invites
                WHERE code = p_code
                LIMIT 1;
            $$;
        SQL);
    }
};
