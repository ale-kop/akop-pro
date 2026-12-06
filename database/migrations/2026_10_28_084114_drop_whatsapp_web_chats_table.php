<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Chrome extension's capture channel was removed, and with it the only
     * reader and writer of this table. The table lingered in production because
     * `migrate:fresh` never drops what no `create` migration builds, so this is
     * the one-shot that clears it there — see AGENTS.md, "A one-shot that has to
     * touch every tenant is a migration, not a command".
     *
     * `IF EXISTS` because a fresh build never created it (its create migration
     * is gone), and dropping the table drops its `tenant_isolation` policy with
     * it. No `down()`: the project does not roll back.
     */
    public function up(): void
    {
        Schema::dropIfExists('whatsapp_web_chats');
    }
};
