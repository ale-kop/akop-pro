<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything that happened with a customer — messages, calls, notes.
 *
 * AGENTS.md, "Two rules for anything that writes an `Interaction`", is the
 * contract every writer keeps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // Nullable: an interaction can be general relationship contact with
            // no specific deal attached.
            $table->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type'); // call | email | whatsapp | meeting | note | linkedin | other
            $table->text('content')->nullable();
            $table->text('summary')->nullable()->comment('AI Generated');
            $table->timestamp('occurred_at');
            $table->json('metadata')->nullable();

            // The claim on a message that can reach us by more than one
            // channel. A conversation captured from WhatsApp Web and the same
            // one arriving through the Coexistence webhook share no id, so the
            // key is built from the message itself (`MessageFingerprint`) and
            // the unique index below is what decides — a check followed by an
            // insert leaves a window where two writers both find nothing.
            $table->string('dedup_key', 64)->nullable();

            $table->timestamps();
            $table->softDeletes();

            // Customer timeline (most critical query)
            $table->index(['customer_id', 'occurred_at']);
            // Salesperson activity feed
            $table->index(['organization_id', 'user_id', 'occurred_at']);
            // Filter by interaction type across org
            $table->index(['organization_id', 'type', 'occurred_at']);
        });

        // Partial on live rows: a purged capture is soft-deleted, and a row that
        // no longer exists must not stop the same message from being captured
        // again when the seller re-adds the contact.
        DB::statement('
            CREATE UNIQUE INDEX interactions_dedup_key_unique
                ON interactions (organization_id, dedup_key)
                WHERE dedup_key IS NOT NULL AND deleted_at IS NULL
        ');

        // The dedupe lookup on every inbound webhook and every outbound send
        // (`RecordOutboundMessage`, `RecordWhatsAppEvent`). An expression index
        // rather than a generated column: `wa_message_id` only exists inside
        // `metadata` for rows that are WhatsApp messages, and the partial keeps
        // notes and calls out of it.
        DB::statement("
            CREATE INDEX interactions_wa_message_id_idx
                ON interactions ((metadata->>'wa_message_id'))
                WHERE metadata->>'wa_message_id' IS NOT NULL
        ");

        // `DashboardOverviewService::failedMessagesCount()`, on every dashboard
        // load. The predicate mirrors `Interaction::scopeFailed()` exactly, so
        // it only carries the rows that scope ever matches.
        DB::statement("
            CREATE INDEX interactions_failed_by_user_idx
                ON interactions (organization_id, user_id, occurred_at)
                WHERE metadata->>'wa_status' = 'failed'
        ");

        // `deals.value_interaction_id` — which message a deal's value was read
        // out of. Added here because the two tables point at each other, and
        // this one is created second.
        Schema::table('deals', function (Blueprint $table) {
            $table->foreign('value_interaction_id')->references('id')->on('interactions')->nullOnDelete();
        });

        DB::statement('ALTER TABLE interactions ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON interactions
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
