<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The agenda: two kinds of entry — something to do (`task`) and something that
 * happens (`event`) — always about a customer, sometimes about one of their
 * negotiations.
 *
 * `kind` and `source` are plain strings with a default, backed by PHP enums. A
 * PostgreSQL enum type would put the vocabulary in two places and make adding a
 * third kind a migration rather than an enum case.
 *
 * Soft-deleted, and that is a measurement rather than a convenience. Deleting
 * an automatic entry is how somebody disagrees with it; with the row gone, the
 * disagreement was unreadable five minutes later. Whether anybody reads the
 * extracted entries at all is the answer the whole extraction rests on, and a
 * list nobody corrects and nobody ticks off is a feature failing while every
 * model metric says it is fine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agenda_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // Required: an entry with nobody attached is a note, and this app
            // has somewhere else for notes.
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // "Ligar para a Marina no aniversário" belongs to the relationship
            // and to no deal; "mandar a proposta revisada" belongs to one.
            // Deleting a deal must not take the salesperson's tasks with it —
            // what was promised was promised to a person.
            $table->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();

            // The message an automatic entry came out of, which is what answers
            // "why does this exist?" months later.
            $table->foreignId('interaction_id')->nullable()->constrained()->nullOnDelete();

            // Where the conversation scan says "I have read this commitment
            // before". The sliding window re-reads a negotiation every time it
            // falls quiet, so the same commitment is extracted on pass after
            // pass, worded differently each time. **The entry is written every
            // time** — not writing it would trade a duplicate somebody deletes
            // in a second for a suppressed customer request nobody can see —
            // and this records what the scan believed. Read as a question,
            // never as a fact: the customer's panel shows the row and what it
            // looks like a copy of; only the aggregate read-outs leave it out.
            // `nullOnDelete()`, because the original is soft-deleted in normal
            // use and a force delete of it must release this row.
            $table->foreignId('duplicate_of_id')->nullable()->constrained('agenda_entries')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind')->default('task');
            $table->string('title');
            $table->text('description')->nullable();

            // On a task it is a deadline and on an event the day the thing
            // happens — what "due" means in both readings.
            $table->date('due_date')->nullable();

            // A `time`, not a timestamp: `due_date` stays the single answer to
            // "what day is this on", and a second column that also carries a
            // date is how two screens end up disagreeing about which day an
            // entry belongs to. It applies to both kinds — "ligar às 15h" is a
            // perfectly ordinary task.
            $table->time('start_time')->nullable();
            $table->boolean('done')->default(false);

            // Who put the row here: `manual` from the customer screen,
            // `assistant` from WhatsApp, `auto` from the conversation scan. Not
            // derivable from `created_by`, which is null for an automatic entry
            // *and* for one whose author was force-deleted.
            $table->string('source')->default('manual');

            $table->timestamps();
            $table->softDeletes();

            // Latest entries for a customer
            $table->index(['customer_id', 'created_at']);
            $table->index('due_date');
            // The deal panel's own list of what is outstanding on it.
            $table->index(['deal_id', 'due_date']);
            // "What did people throw away?" — the question that starts from the
            // column itself.
            $table->index('deleted_at');
        });

        // The one rule that separates the two kinds, stated where it cannot be
        // routed around: an event is not something you tick off.
        DB::statement("
            ALTER TABLE agenda_entries
            ADD CONSTRAINT agenda_entries_events_are_never_done
            CHECK (kind <> 'event' OR done = false)
        ");

        // The daily digest, the agenda command and the calendar: by day, then
        // by hour within it. Partial because an entry with no date never
        // matches those queries.
        DB::statement('
            CREATE INDEX agenda_entries_due_date_lookup_idx
                ON agenda_entries (organization_id, due_date, start_time, customer_id)
                WHERE due_date IS NOT NULL
        ');

        DB::statement('ALTER TABLE agenda_entries ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON agenda_entries
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
