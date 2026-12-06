<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a device's pairing triage stands, copied from the sidecar by
 * `SyncLinkedDevice` so the home's card can say "choose the personal chats
 * before …" without asking the sidecar on every render. The list itself is
 * never copied: the triage screen asks for it live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_linked_devices', function (Blueprint $table) {
            // none | pending | done | expired
            $table->string('triage_state', 20)->default('none')->after('business');
            $table->timestamp('triage_expires_at')->nullable()->after('triage_state');
        });
    }
};
