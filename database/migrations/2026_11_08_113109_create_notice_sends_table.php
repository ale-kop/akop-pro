<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per proactive notice AKOP Pro tried to send a salesperson
 * (docs-and-specs/proactive-notices.md).
 *
 * The send is the unit, so what it is about, who got it and how it went are one
 * fact each: a daily cap counts rows, a link names a row, and the figures per
 * notice are a query. `user_id` is who it went to at the time; a later change of
 * the customer's seller does not rewrite it, and the row outlives the person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notice_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notice', 64);

            // Where the notice's link goes. Null is the person's home.
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();

            $table->string('outcome', 16);
            $table->string('wa_message_id')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->boolean('opened_after_login')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'notice', 'created_at']);
        });

        DB::statement('ALTER TABLE notice_sends ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON notice_sends
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
