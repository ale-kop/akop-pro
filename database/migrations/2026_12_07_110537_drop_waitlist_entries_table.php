<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The waiting list went with the marketing site, the only thing that wrote
     * to it. It was empty in production when this was written (2026-12-07).
     */
    public function up(): void
    {
        Schema::dropIfExists('waitlist_entries');
    }
};
