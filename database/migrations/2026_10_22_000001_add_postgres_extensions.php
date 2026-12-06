<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The two extensions the app's searches stand on, both **trusted** (PG 13+), so
 * the database owner creates them without being a superuser — which is exactly
 * what `akop_pro_super` is (`NOSUPERUSER`, see the README). Their functions are
 * executable by PUBLIC, so `akop_pro_rls`, owner of nothing, calls them like
 * any built-in.
 *
 * - `pg_trgm` — the trigram indexes on company and customer names.
 * - `unaccent` — so that searching is not a question about accents. "Sonia" and
 *   "Sônia" are the same person; see `App\Support\Search\Unaccented`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');
    }
};
