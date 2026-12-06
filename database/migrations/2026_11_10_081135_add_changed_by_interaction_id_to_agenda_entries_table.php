<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The message that made the scan move or call off an event it wrote
     * (`RecordAppointments`). With `deleted_at` it says which of the two
     * happened, and without it a removal by the scan reads exactly like one
     * by the seller. The after-audit's bar (docs-and-specs/scan-appointments.md)
     * is "none removed without a message that calls it off", and that can
     * only be checked against this column.
     */
    public function up(): void
    {
        Schema::table('agenda_entries', function (Blueprint $table) {
            $table->foreignId('changed_by_interaction_id')->nullable()->after('interaction_id')
                ->constrained('interactions')->nullOnDelete();
        });
    }
};
