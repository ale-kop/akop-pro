<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which reads inherited nothing: "Reler do zero" and the weekly rebuild
     * (README.md, "One section about the customer"). The rebuild
     * asks when a customer was last read from scratch, and that is a fact
     * about the row rather than something to infer from dates. Every row
     * written before this reads `false`, which is what makes every customer
     * due for a first rebuild.
     */
    public function up(): void
    {
        Schema::table('conversation_insights', function (Blueprint $table) {
            $table->boolean('from_scratch')->default(false)->after('status');
        });
    }
};
