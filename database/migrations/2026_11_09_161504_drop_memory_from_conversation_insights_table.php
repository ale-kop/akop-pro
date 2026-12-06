<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The shadow customer memory failed its audit twice and was retired
     * (README, "One model-written summary of the customer is not the plan"). Nothing else
     * read the column, and a run would rebuild it for cents.
     */
    public function up(): void
    {
        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->dropColumn('memory');
        });
    }
};
