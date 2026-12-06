<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which experiment run a model call belonged to, when it belonged to one.
 *
 * `akop:compare-context` calls the same models the product does, under the same
 * features, on a real organization's customers — and that spend is real spend,
 * so it stays in the meter rather than being skipped. What this column adds is
 * the ability to tell it apart: null for everything the product does on its
 * own, the run's id for an experiment. `Measured::as()` cannot carry it,
 * because the services nest their own call and the inner feature wins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->string('experiment')->nullable()->after('invocation_id');
        });
    }
};
