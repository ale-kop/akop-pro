<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The steps a negotiation moves through, configurable per organization.
 *
 * An imobiliária and a consultancy do not sell in the same steps, so the ladder
 * is data rather than an enum. What is *not* data is where each step ends up:
 * `status` is one of the three invariant outcomes — open, won, lost — and every
 * stage declares which it belongs to.
 *
 * **That column is the whole design.** With the outcome living only in the
 * stage's name, an organization renaming "Sucesso" to "Fechado :)" or deleting
 * it would silently break every report that asks what was won — and break it
 * quietly, since the rows are still there and still counted somewhere else.
 * Naming is theirs; the three outcomes are the product's.
 *
 * Multiple `lost` stages are expected rather than tolerated: "Perdido para
 * concorrente", "Sem verba" and "Sumiu" all close a deal the same way, and
 * having them as stages is how loss analysis exists without a second concept
 * bolted on beside it.
 *
 * `stale_after_days` is per stage and nullable, because "parado" means
 * different things in different steps: a month in "Negociando" is ordinary and
 * a month in "Proposta enviada" is the thing somebody needs to be told about. A
 * single organization-wide number would fire on the ordinary case, and an alert
 * that fires wrongly twice gets muted — taking the useful one with it, which is
 * the failure `SendAssistantDigest`'s docblock already describes. Null means
 * this step is never chased.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deal_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            $table->string('name');

            // Not a PostgreSQL enum type, matching `customers.source` and
            // `agenda_entries.kind`: the vocabulary lives in `DealStatus`, and a
            // fourth outcome would otherwise be a migration rather than a case.
            $table->string('status');

            $table->unsignedSmallInteger('position');

            $table->unsignedSmallInteger('stale_after_days')->nullable();

            $table->timestamps();

            // The board, in order.
            $table->index(['organization_id', 'position']);
        });

        DB::statement('ALTER TABLE deal_stages ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON deal_stages
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");

        // The three outcomes, at the level that cannot be talked out of it. A
        // stage row carrying `status = 'negociando'` would put a deal in a
        // state nothing reads, and the symptom would be a deal missing from
        // every list rather than an error.
        DB::statement("
            ALTER TABLE deal_stages
            ADD CONSTRAINT deal_stages_status_is_an_outcome
            CHECK (status IN ('open', 'won', 'lost'))
        ");
    }
};
