<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `organization_id` on `media` — the column the RLS policy evaluates.
 *
 * `media` is not one of our tables: the schema belongs to MediaLibrary, and the
 * migration next to this one is a published copy of the package's stub. Editing
 * that copy would erase the boundary between what Spatie defined and what we
 * added — and it is exactly that boundary that saves the day when the package
 * changes its schema:
 *
 *   1. republish the new stub (`vendor:publish --tag=medialibrary-migrations`);
 *   2. diff it against the current copy, which is still identical to the
 *      previous version;
 *   3. this migration keeps applying without needing to be reconciled with
 *      anything.
 *
 * Worth remembering that `composer update` overwrites nothing here — it only
 * replaces `vendor/`, and `database/migrations/` is application code. The reason
 * to separate them is the readability of the boundary, not the risk of being
 * overwritten.
 *
 * Not nullable: `NULL` matches no policy, so a row without an organization would
 * be invisible to everyone — a silently orphaned file, instead of an error. The
 * policy itself is here too: it is ours, not the package's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->foreignId('organization_id')->after('id')->constrained()->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE media ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON media
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
