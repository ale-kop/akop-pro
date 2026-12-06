<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The address stops being the key of the account and becomes optional
     * contact data — see docs-and-specs/phone-first-onboarding.md, Decision 3.
     *
     * The unique index is on `LOWER(email)` and admits any number of NULLs, so it
     * stays as it is.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });
    }
};
