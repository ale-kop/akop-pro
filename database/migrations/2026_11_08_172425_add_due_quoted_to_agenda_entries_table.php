<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether somebody said an automatic entry's date. The scan fills three days
 * from now when nobody did, and an audit on 2026-11-08 found that was 14 of 16
 * entries, so "past its date" meant nothing for most of them.
 *
 * False for every row that exists: nothing recorded which ones were said, and
 * calling a date unknown is the safe direction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agenda_entries', function (Blueprint $table) {
            $table->boolean('due_quoted')->default(false)->after('due_date');
        });
    }
};
