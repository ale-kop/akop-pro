<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A seller's WhatsApp linked to the direct connection, the linked-device channel
 * (docs-and-specs/whatsapp-linked-device.md): one row per pairing, never
 * reused — a device that ended stays ended, and pairing again is a new row.
 *
 * Credentials are not here. They live in the sidecar's own store, readable
 * only by its OS user; this row is what Laravel knows *about* the device.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_linked_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // The seller whose handset this is. Nullable only so that a force
            // delete of the user releases the row instead of aborting.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // The seller's own number, E.164 digits: the pairing code is bound
            // to it, which is what makes "the line is the login handset" hold.
            $table->string('phone', 20);

            // pairing | connected | reconnecting | paused | degraded | ended
            $table->string('status', 20)->default('pairing');

            // What the phone said at pair-success: `iphone`, `smbi`… and whether
            // a `biz` node came with it (a WhatsApp Business app number).
            $table->string('platform', 30)->nullable();
            $table->boolean('business')->default(false);

            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamp('last_disconnected_at')->nullable();
            $table->unsignedSmallInteger('last_disconnect_code')->nullable();

            // The risk copy the seller agreed to, by hash: new wording, new version.
            $table->string('risk_notice_version', 64)->nullable();
            $table->timestamp('risk_acknowledged_at')->nullable();

            $table->timestamp('ended_at')->nullable();
            // us | phone | whatsapp | system
            $table->string('ended_by', 20)->nullable();
            $table->string('end_reason', 100)->nullable();
            // result | stream_401 | unconfirmed | not_attempted
            $table->string('unlink_outcome', 20)->nullable();

            // How far Laravel has read the sidecar's event trail for this device.
            $table->unsignedBigInteger('events_read_seq')->default(0);

            $table->timestamps();

            $table->index(['organization_id', 'user_id']);
        });

        // One live device per number, across every organization. An index is
        // not filtered by RLS, which is the point: two organizations must not
        // both be reading the same handset.
        DB::statement('
            CREATE UNIQUE INDEX whatsapp_linked_devices_live_phone_unique
                ON whatsapp_linked_devices (phone)
                WHERE ended_at IS NULL
        ');

        DB::statement('ALTER TABLE whatsapp_linked_devices ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON whatsapp_linked_devices
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
