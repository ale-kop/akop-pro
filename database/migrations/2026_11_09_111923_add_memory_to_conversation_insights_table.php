<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The shadow customer memory. On the read rather than in a table of its
     * own, so that every path that deletes a read takes it along and the
     * existing policy already covers it.
     */
    public function up(): void
    {
        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->json('memory')->nullable()->after('content');
        });
    }
};
