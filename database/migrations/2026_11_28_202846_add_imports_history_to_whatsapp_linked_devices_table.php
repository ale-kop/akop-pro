<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this device's pairing history may be written: false when the
 * organization had chosen not to import the conversations already on the phone
 * at the moment the seller paired. Fixed at pairing — the sidecar keeps the
 * same answer in the session's triage state and is what enforces it — and kept
 * here for the screens, which say which applies before the seller triages.
 * Every device paired before the decision governed the direct connection imported its
 * history, hence the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_linked_devices', function (Blueprint $table) {
            $table->boolean('imports_history')->default(true)->after('triage_expires_at');
        });
    }
};
