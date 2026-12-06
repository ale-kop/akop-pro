<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A conversation between two colleagues is a `customers` row of its own
     * kind, owned by the seller whose channel heard it (spec,
     * colleague-conversations.md). `colleague_user_id` is the other person.
     *
     * The one unique rule on `whatsapp_number` becomes two: a number is still
     * at most one customer per organization, and at most one thread per owner,
     * so a colleague can be a thread under every teammate who talks to them
     * without ever being a second customer. Both keep the old index's
     * conditions — most rows have no number, and a removed row must not stop
     * the same person coming back.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('kind', 16)->default('customer')->after('organization_id');
            $table->foreignId('colleague_user_id')->nullable()->after('assigned_to')->constrained('users')->nullOnDelete();
        });

        DB::statement('DROP INDEX customers_organization_id_whatsapp_number_unique');

        DB::statement("
            CREATE UNIQUE INDEX customers_organization_id_whatsapp_number_unique
                ON customers (organization_id, whatsapp_number)
                WHERE kind = 'customer' AND whatsapp_number IS NOT NULL AND deleted_at IS NULL
        ");

        DB::statement("
            CREATE UNIQUE INDEX customers_colleague_thread_unique
                ON customers (organization_id, assigned_to, whatsapp_number)
                WHERE kind = 'colleague' AND whatsapp_number IS NOT NULL AND deleted_at IS NULL
        ");
    }
};
