<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A **negócio** — a negotiation over one product or service, open, won or
 * lost. One customer can have several, run by different salespeople.
 *
 * ## The step it is on
 *
 * `stage_id` points at the organization's own ladder (`deal_stages`). It is
 * nullable in the schema and never null in practice: every writer files a deal
 * on a step. `restrictOnDelete`, not `nullOnDelete`: a stage with deals on it
 * must be emptied before it can go, because the alternative is a deal that
 * silently belongs to no step and therefore appears on no board. Refusing the
 * delete is a message somebody can act on; a vanishing deal is not.
 *
 * `status` stays even though the stage decides it, and that is deliberate.
 * Deriving it would put a join on `openDeal()`, on the dashboard and on every
 * policy read; keeping it is one denormalised column with exactly one writer —
 * `Deal::moveTo()` — and `status` is absent from `$fillable` so no `update()`
 * anywhere can reach it. Same shape as `users.is_superadmin`, for the same
 * reason: a value that must not be settable from a form.
 *
 * ## Money
 *
 * `value_cents`, integer, in the same spirit as `usage_events.cost_micros`: a
 * float is not money, and the smallest unit that ever appears on a Brazilian
 * proposal is the centavo. Nullable because **unknown is not zero** — a deal
 * nobody has priced yet must not be summed as free, and a report that adds it
 * in as zero understates a pipeline without saying so.
 *
 * `value_source` is what keeps an extracted number from passing as a stated
 * one. A number pulled out of a conversation is a *candidate*: "eles me
 * ofereceram por 12 mil" is the competitor's price, and written as fact it
 * would land in the owner's report as this deal's value. So the column records
 * how the figure got here, `value_interaction_id` records which message it came
 * out of, and only `informed` — a person typed or confirmed it — is allowed to
 * be treated as true. That column's foreign key is added with `interactions`,
 * which is created after this table and points back at it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // The deal's owner — may differ from the customer's own
            // assigned_to, since one customer can have several deals run by
            // different salespeople.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('stage_id')->nullable()->constrained('deal_stages')->restrictOnDelete();

            // When it arrived on that step, which is the only clock "parado há
            // X dias" can be read from. `updated_at` moves when somebody fixes
            // a typo in the title, and `opened_at` is when the negotiation
            // began — a deal three months old that reached "Proposta enviada"
            // yesterday is not stale, and both of those would say it is.
            $table->timestamp('stage_entered_at')->nullable();

            // When the assistant last asked whether this negotiation had
            // closed. "Fechou" is almost never said out loud, and this is what
            // keeps asking from becoming nagging: an ignored question and an
            // explicit "ainda" both buy the same quiet week. Null means never
            // asked. Deliberately not `stage_entered_at`: postponing by
            // pretending the deal just arrived on its step would make every
            // staleness read lie.
            $table->timestamp('closing_asked_at')->nullable();

            $table->string('title');
            $table->string('status')->default('open');
            $table->bigInteger('value_cents')->nullable();
            $table->string('value_source')->nullable();
            $table->unsignedBigInteger('value_interaction_id')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            // Newest deals for a customer (the panel's main query)
            $table->index(['customer_id', 'created_at']);
            // Reporting: open deals per organization
            $table->index(['organization_id', 'status']);
            // The board
            $table->index(['organization_id', 'stage_id']);
            // The closing sweep: open deals nobody has been asked about, or
            // asked about long enough ago.
            $table->index(['organization_id', 'status', 'closing_asked_at']);
        });

        // The two halves of a price are one fact. A source with no figure is a
        // row that says "somebody told us" and cannot say what; a figure with no
        // source is one nobody can decide whether to trust.
        DB::statement('
            ALTER TABLE deals
            ADD CONSTRAINT deals_value_carries_its_source
            CHECK ((value_cents IS NULL) = (value_source IS NULL))
        ');
        DB::statement("
            ALTER TABLE deals
            ADD CONSTRAINT deals_value_source_is_known
            CHECK (value_source IS NULL OR value_source IN ('informed', 'extracted'))
        ");

        DB::statement('ALTER TABLE deals ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON deals
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
