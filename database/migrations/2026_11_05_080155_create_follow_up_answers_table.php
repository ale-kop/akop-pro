<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a salesperson answered when the home asked "Posso…?" about something
 * that went cold.
 *
 * The question itself is never stored — it is a function of the record right
 * now (the deal's stage and age, the promise's date), so it is read live on
 * every visit. What is stored is the one thing nothing else can reconstruct:
 * that a person was asked and what they said. Two readers need it:
 *
 * - **the queue**, so an answered question stays quiet until `quiet_until`
 *   instead of coming back on the next page load;
 * - **the owner**, who wants to know which suggestions get taken and which get
 *   waved away before any of them is allowed to act on its own.
 *
 * `undo` carries the state the action replaced, so "Desfazer" can put it back
 * rather than guess. `undone_at` keeps the row: a misclick that was taken back
 * is itself something worth counting, and a delete would erase it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('follow_up_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // `users` is soft-deleted, so this fires only on a force delete —
            // and nullable, because what was answered outlives who answered it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // What the question was about. The signal says which table
            // `subject_id` points into (a deal, or an agenda entry), which is
            // why there is no foreign key: a deleted subject leaves the answer
            // standing as a record that the question was asked.
            $table->string('signal', 32);
            $table->unsignedBigInteger('subject_id');

            $table->string('action', 32);
            $table->timestamp('quiet_until');

            $table->jsonb('undo')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            // The queue's question: is this customer inside a quiet period? An
            // answer quiets the customer, not just the one signal it was about —
            // otherwise "lembrar em 7 dias" on a stale deal would be followed,
            // on the same page, by a question about that customer's promise.
            $table->index(['customer_id', 'quiet_until']);
        });

        DB::statement('ALTER TABLE follow_up_answers ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON follow_up_answers
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
