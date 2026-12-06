<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What each organization consumed, and what it cost.
 *
 * One row per billable act — an AI call today, an outbound WhatsApp message
 * next. Both meters share a table because the question the support console
 * asks is a single one ("what does this organization cost, and how much does
 * it use?"), and answering it from two tables means every screen and every
 * aggregate joins them back together.
 *
 * There is no backfill. Usage is an event, not a state that can be recomputed
 * from the rows that survive — the day this ships is the day the history
 * starts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // Whose consumption it was. Nullable because the assistant's own
            // upkeep (a rolling re-read queued by the webhook) belongs to the
            // organization without belonging to any one person.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // What produced it — the enum also decides `kind` and `payer`, so
            // an impossible combination cannot be written by hand.
            $table->string('feature');
            $table->string('kind');

            // **The column that keeps two different people's money apart.**
            // AKOP pays for the AI and for what the assistant sends; the
            // organization pays Meta for what leaves through their own WABA.
            // Summing the two produces a number that is nobody's bill.
            $table->string('payer');

            $table->string('provider')->nullable();
            $table->string('model')->nullable();

            // Tokens for an AI call, message counts for WhatsApp — the shape
            // differs per kind and only the report reads it.
            $table->json('units')->nullable();

            /*
             * Micro-dollars (1e-6 USD), integer, frozen at write time.
             *
             * Integer because money is never a float. Micros because the
             * classifier's cheapest call costs on the order of 1,500 of
             * them — in cents it would round to zero and the assistant would
             * look free.
             *
             * Frozen, and not computed on read, because prices move: the rate
             * this row was priced at is a fact about the day it happened. A
             * report that recalculated history against today's table would
             * silently restate last month every time Anthropic or Meta changed
             * a number, and nobody could tell a usage change from a price
             * change. `price_version` says which table produced the figure.
             *
             * NULL is deliberate and distinct from zero: it means the model was
             * not in the price table, so the tokens are recorded but unpriced.
             * SUM() skips it instead of quietly reporting a free call.
             */
            $table->bigInteger('cost_micros')->nullable();
            $table->string('price_version')->nullable();

            // laravel/ai's own id for the call. Unique so a listener that fires
            // twice — a retried delivery, a double registration — cannot bill
            // the same call twice. A *job* retry legitimately makes a second
            // call, with its own id, and must be counted: that is real money.
            $table->string('invocation_id')->nullable()->unique();

            $table->timestamp('occurred_at');
            $table->timestamps();

            // The two questions every report asks: this organization over a
            // period, and this organization broken down by what produced it.
            $table->index(['organization_id', 'occurred_at']);
            $table->index(['organization_id', 'feature']);
        });

        // Tenant data like everything else: a support console that reads across
        // organizations goes through a SECURITY DEFINER function exposing
        // aggregates, never by loosening this.
        DB::statement('ALTER TABLE usage_events ENABLE ROW LEVEL SECURITY');

        DB::statement("
            CREATE POLICY tenant_isolation ON usage_events
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
