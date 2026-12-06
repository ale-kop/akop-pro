<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What stood out in a conversation — "Atenção", "Quem decide", "A favor",
 * "Prazo" — one row per thing said, anchored to the message that said it.
 *
 * Written by the conversation scan (`App\Actions\Agenda\RecordPendingRequests`),
 * in the same model call that finds tasks and promises, so it costs no call of
 * its own.
 *
 * **Stored, and the clock is why that is allowed** (AGENTS.md, "Three clocks").
 * A row says "on this day, in this message, the customer said this" — still true
 * in three months. What goes stale is its relevance, and that is decided when it
 * is shown (`App\Enums\HighlightKind::freshForDays()`), never by
 * rewriting it.
 *
 * - **`interaction_id` is required and cascades.** A highlight that cannot point
 *   at what was said is a claim, and one whose message was deleted is a claim
 *   about something nobody can read any more.
 * - **One per message and kind** — the scan re-reads the tail of a conversation
 *   on every pass, and the same sentence would otherwise be extracted again,
 *   worded differently, every time.
 * - **Soft-deleted**, for the reason agenda entries are: "Não é isso" is how a
 *   salesperson disagrees with what a model read, and that disagreement is the
 *   only measure of whether these are right. It also keeps the rejected one
 *   from being written again by the next pass.
 * - **`resolved_at`** is a later reading saying the thing no longer holds — the
 *   objection was overcome, the date moved. Kept rather than deleted: it did
 *   hold, on the day it was said.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_highlights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('interaction_id')->constrained()->cascadeOnDelete();

            $table->string('kind', 32);

            // The model's one line about it, in its own words — shown to
            // anybody who may see the customer, as a task's description is.
            $table->string('text', 255);

            // The customer's (or the salesperson's note's) exact words. Shown
            // only to whoever may read the message, and only while the message
            // still says them.
            $table->text('quote');

            // "Prazo" only: the day the quoted phrase names, parsed by PHP and
            // never by the model.
            $table->date('due_on')->nullable();

            $table->timestamp('resolved_at')->nullable();

            // Who said "Não é isso". Nullable: what was rejected outlives who
            // rejected it.
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['interaction_id', 'kind']);
            $table->index(['customer_id', 'resolved_at']);
        });

        DB::statement('ALTER TABLE conversation_highlights ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON conversation_highlights
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
