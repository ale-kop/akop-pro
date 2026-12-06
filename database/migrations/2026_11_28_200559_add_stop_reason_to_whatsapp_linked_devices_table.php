<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why the sidecar stopped reading a device that is `paused` or `degraded`,
 * as the sidecar names it (`fleet_stop`, `breaker_open`, `reconnect_storm`…).
 * The status alone cannot tell a fleet stop, which resumes by itself, from a
 * session that stopped on its own, which the seller may have to reconnect —
 * and the setup flow must not offer "Desconectar" for the first one, since
 * disconnecting ends a device the resume would have brought back. Null
 * whenever the device is reading.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_linked_devices', function (Blueprint $table) {
            $table->string('stop_reason', 100)->nullable()->after('status');
        });
    }
};
