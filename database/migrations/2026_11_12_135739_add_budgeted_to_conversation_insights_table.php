<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which reads spend from the unasked-read budget: the ones the daily
     * rebuild started (README.md, "One section about the customer",
     * part A). A fact of the row and not of the job, for the reason
     * `from_scratch` is one: two jobs can point at one row, and a person's
     * "Reler do zero" taking over the rebuild's row has to un-budget it for
     * whichever job reaches the row first (second roast, 2026-11-12).
     * Every row before this reads `false`, and none was the rebuild's: the
     * rebuild had not run yet in production.
     */
    public function up(): void
    {
        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->boolean('budgeted')->default(false)->after('from_scratch');
        });
    }
};
