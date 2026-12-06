<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of the conversation scan's answer survived PHP's checks, per day.
 *
 * `PendingRequestService` drops whatever it cannot stand behind (a highlight
 * whose quote is not in the message, a task facing the wrong way) without an
 * error, so a model that paraphrases more than the last one looks like quieter
 * customers. These counts are what the weekly digest reads to tell the two
 * apart.
 *
 * **This table is outside RLS, and it has to be.** It is AKOP Pro's own
 * measurement of a model, read by the scheduler across every organization, and
 * it holds no tenant data: a day, a model name, an effort and counts.
 * `organization_id` is deliberately not a column. Under a policy the digest
 * could only reach it through a new `SECURITY DEFINER` function, which is a
 * hole in RLS cut for a number that belongs to nobody.
 *
 * Model and effort are part of the key so that changing either mid-week shows
 * the two settings side by side instead of averaging them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_tallies', function (Blueprint $table) {
            // The app's own (naive) wall clock, like every other date here.
            $table->date('day');
            $table->string('model');

            // '' when no effort is configured: a primary key column cannot be
            // null, and "none" is a setting worth keeping apart from "low".
            $table->string('effort')->default('');

            // Every reading PHP got to check, and the ones about a customer —
            // a colleague thread yields no highlights, so the highlight ratio
            // is out of `customer_scans`, not `scans`.
            $table->unsignedInteger('scans')->default(0);
            $table->unsignedInteger('customer_scans')->default(0);

            $table->unsignedInteger('pending_proposed')->default(0);
            $table->unsignedInteger('pending_kept')->default(0);
            $table->unsignedInteger('promises_proposed')->default(0);
            $table->unsignedInteger('promises_kept')->default(0);
            $table->unsignedInteger('highlights_proposed')->default(0);
            $table->unsignedInteger('highlights_kept')->default(0);

            $table->timestamps();

            $table->primary(['day', 'model', 'effort']);
        });
    }
};
