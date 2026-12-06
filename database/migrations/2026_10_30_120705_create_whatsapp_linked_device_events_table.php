<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The trail of one linked device: paired, connected, disconnected (and why),
 * paused, ended, unlinked. Append-only, and it never holds a message, a
 * number or a name — the question it answers is "what happened to this
 * device", without reading anybody's content.
 *
 * Most rows are copied from the sidecar's own trail, numbered by `seq`; the
 * few Laravel records itself (a refusal before the sidecar was asked) have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_linked_device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_linked_device_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('seq')->nullable();
            $table->string('type', 40);
            $table->integer('code')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            // A trail read twice is not two trails.
            $table->unique(['whatsapp_linked_device_id', 'seq']);
        });

        DB::statement('ALTER TABLE whatsapp_linked_device_events ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON whatsapp_linked_device_events
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
