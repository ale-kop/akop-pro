<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            $table->json('content')->nullable(); // null on a failed attempt — see App\Services\ConversationInsightService
            $table->string('status')->default('pending'); // pending|processing|done|failed
            $table->string('generated_by')->nullable();
            $table->string('model_version')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // Latest insight per customer (the only query this table serves)
            $table->index(['customer_id', 'created_at']);
        });

        DB::statement('ALTER TABLE conversation_insights ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON conversation_insights
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
