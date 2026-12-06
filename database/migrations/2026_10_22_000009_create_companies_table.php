<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An organization's companies. Soft-deleted: deleting one leaves
     * `customers.company_id` standing, and the SoftDeletes scope is what makes
     * `$customer->company` read as null — restoring the row restores the
     * attachments. Never resolved by a bare name match: see
     * `AttachCustomerToCompany::byName()`.
     */
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('cnpj', 18)->nullable();
            $table->json('metadata')->nullable()->comment('{"industry":"...","website":"..."}');
            $table->timestamps();
            $table->softDeletes();

            // Active companies list
            $table->index(['organization_id', 'deleted_at']);
            // Name search + filter
            $table->index(['organization_id', 'name']);
        });

        DB::statement('CREATE INDEX companies_name_trgm_idx ON companies USING GIN (name gin_trgm_ops)');

        DB::statement('ALTER TABLE companies ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON companies
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
