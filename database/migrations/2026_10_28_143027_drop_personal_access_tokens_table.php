<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sanctum was removed — the Chrome extension was the only thing that ever
     * minted one of these tokens — and its `create` migration went with it.
     * The table lingers in production because `migrate:fresh` never drops what
     * no migration builds, so this is the one-shot that clears it there.
     *
     * `IF EXISTS` because a fresh build never creates it. No `down()`: the
     * project does not roll back.
     */
    public function up(): void
    {
        Schema::dropIfExists('personal_access_tokens');
    }
};
