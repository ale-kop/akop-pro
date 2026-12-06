<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which currency `cost_micros` is in.
 *
 * Until now the column was micro-dollars by definition, and a column that
 * cannot say otherwise had no room for the one bill that is not in dollars:
 * Meta invoices a Brazilian WABA in reais (since 2026-07-01), while Anthropic
 * and OpenAI still charge in USD. Reinterpreting the column as micro-reais
 * would have silently restated every row already written, so each row says what
 * its own figure is in instead.
 *
 * The default is USD because that is exactly what every existing row is,
 * WhatsApp rows included — they were priced from a dollar table. Nothing is
 * backfilled and nothing is converted: there is no exchange rate anywhere in
 * this, on purpose. Two currencies are reported side by side and never added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->char('currency', 3)->default('USD')->after('cost_micros');
        });
    }
};
