<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The people an organization sells to. Most rows are written by the
     * WhatsApp webhook, which is why `whatsapp_number` carries the one unique
     * rule below.
     *
     * There is no `stage` here: the step belongs to a negotiation, not to the
     * person, and lives on `deals`.
     */
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();

            // Nullable because the FK is `nullOnDelete`, and the two have to
            // agree: a NOT NULL column told to become NULL aborts the DELETE
            // with a 23502 instead of releasing the row. It does not fire in the
            // normal flow — `User` uses SoftDeletes — but the clause exists
            // precisely for the force delete, which is the one case where it
            // would break.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('name');
            $table->string('job_title', 120)->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('whatsapp_number')->nullable();
            $table->string('linkedin_url')->nullable();
            $table->string('source')->default('manual');
            $table->text('notes')->nullable();

            // How far the pending-request scan has already read this
            // customer's conversation — a watermark over **message time**: the
            // `occurred_at` of the newest interaction the last scan considered.
            // That is what makes the scan idempotent. Null means never scanned,
            // which `ScanPendingRequests` reads as "start at the horizon", not
            // "read everything".
            $table->timestamp('pending_requests_covered_until')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // Base query: active customers of an org
            $table->index(['organization_id', 'deleted_at']);
            // Salesperson's customer list
            $table->index(['organization_id', 'assigned_to', 'deleted_at']);
            // Company drill-down
            $table->index(['organization_id', 'company_id']);
            // Email lookup
            $table->index(['organization_id', 'email']);
            // Source filter
            $table->index(['organization_id', 'source']);
        });

        // One line, one customer — enforced where the writes meet rather than
        // by the lookup before the insert: two webhook deliveries for the same
        // first message can be picked up by two workers at once, both read
        // nothing, both insert. Partial: most customers have no WhatsApp, and a
        // removed customer must not stop the same person coming back. It
        // catches a repeat of the same spelling, which is the whole of the
        // race; two spellings of one Brazilian mobile are `PhoneNumber`'s job,
        // in PHP. It also serves the webhook's routing lookup.
        DB::statement('
            CREATE UNIQUE INDEX customers_organization_id_whatsapp_number_unique
                ON customers (organization_id, whatsapp_number)
                WHERE whatsapp_number IS NOT NULL AND deleted_at IS NULL
        ');

        DB::statement('CREATE INDEX customers_name_trgm_idx ON customers USING GIN (name gin_trgm_ops)');

        DB::statement('ALTER TABLE customers ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON customers
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
