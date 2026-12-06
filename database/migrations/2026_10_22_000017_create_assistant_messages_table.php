<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The thread between a salesperson and AKOP Pro's own WhatsApp number.
 *
 * Deliberately not `interactions`, and deliberately not tied to a `customer`.
 * A salesperson asking us for a briefing is not a conversation with a lead —
 * recording it there would open a customer whose phone is the salesperson's
 * own, the exact hazard `RecordOutboundMessage` already documents.
 *
 * It also carries the LGPD trail: a briefing answered over WhatsApp is customer
 * data leaving the app's authenticated perimeter, and this is the only record
 * of what was sent, to whom and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('direction'); // in|out
            $table->text('content');
            $table->string('intent')->nullable();
            $table->string('status')->default('pending'); // pending|processing|done|failed

            // Meta's id, and the deduplication key on every WhatsApp path in
            // this app. Unique because Meta redelivers anything it does not get
            // a 200 for, and a replayed command is a second paid AI call.
            // Outbound rows carry the id of the message we sent, so it stays
            // unique across both directions.
            $table->string('wa_message_id')->nullable()->unique();

            // Holds the pending disambiguation ("achei 3 Joões — responda 1, 2
            // ou 3"): the candidate ids and when the offer expires. A column
            // would be a second state machine for something read once.
            $table->json('metadata')->nullable();

            $table->timestamps();

            // The only query this table serves: this salesperson's recent
            // thread, newest first.
            $table->index(['user_id', 'created_at']);
        });

        DB::statement('ALTER TABLE assistant_messages ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON assistant_messages
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
