<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The canary (spec, "Watching upstream, and the canary"): when AKOP Pro's
 * assistant sends a seller a notice — the morning agenda, most days — the
 * seller's direct-connection device must receive it within fifteen minutes.
 * `canary_sent_at` is when one left; `canary_seen_at` when the device last
 * received one. No message is sent for the canary's sake: every notice
 * already costs what it costs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_linked_devices', function (Blueprint $table) {
            $table->timestamp('canary_sent_at')->nullable()->after('triage_expires_at');
            $table->timestamp('canary_seen_at')->nullable()->after('canary_sent_at');
        });
    }
};
