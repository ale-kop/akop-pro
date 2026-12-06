<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many service messages each business phone number has sent this month.
 *
 * Meta does not charge for the first 1,000 of them per number per month, so the
 * price of a message depends on how many came before it — a fact that has to be
 * known at the moment the cost is frozen onto the row.
 *
 * **This table is outside RLS, and it has to be.** AKOP Pro's assistant sends
 * every organization's replies from one number, so its allowance is shared
 * across all of them. A counter kept under `tenant_isolation` would let each
 * organization see only its own messages and grant every one of them a fresh
 * 1,000. It holds no tenant data — a phone number id, a month and a count — and
 * `organization_id` is deliberately not a column.
 *
 * One row per number per month, so the count is a single atomic upsert rather
 * than a `COUNT(*)` over `usage_events`, which could neither cross tenants nor
 * stay correct under two sends at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_service_counters', function (Blueprint $table) {
            $table->string('phone_number_id');

            // First day of the month, in the app's own (naive) wall clock — the
            // same reading `usage_events.occurred_at` is written in.
            $table->date('month');

            $table->unsignedInteger('messages')->default(0);
            $table->timestamps();

            $table->primary(['phone_number_id', 'month']);
        });
    }
};
