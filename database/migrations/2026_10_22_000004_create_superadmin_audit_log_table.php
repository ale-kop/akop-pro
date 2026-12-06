<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every time AKOP Pro support enters a customer's organization, and everything
 * they change while inside.
 *
 * **This table is AKOP Pro's record, not the tenant's, so it is deliberately
 * outside RLS.** A log the entered organization could filter is a log that
 * disappears exactly when it matters — and its whole purpose is to be readable
 * *across* organizations, by the same people it is a record of.
 *
 * It is append-only: there is no `updated_at`, nothing in the app updates a
 * row, and the one delete is the retention purge (`superadmin:prune-audit-log`),
 * which forgets whole visits.
 *
 * The foreign keys are `nullOnDelete` and duplicated as plain text, which looks
 * redundant and is not. An audit trail that cascades away with the person it
 * describes is not an audit trail — deleting the account would erase the record
 * of what that account did. The id keeps the join useful while both rows exist;
 * the e-mail and the organization name are what survive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('superadmin_audit_log', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_email');

            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('organization_name');

            // The visit this row belongs to, stamped at entry — never inferred
            // from the actor and the clock, which breaks the moment two agents
            // are inside one organization at once.
            $table->uuid('visit_id')->nullable();

            // enter | exit | allow_writes | request | refused
            $table->string('action');

            $table->string('method')->nullable();
            $table->string('path')->nullable();
            $table->string('route_name')->nullable();
            $table->unsignedSmallInteger('status')->nullable();

            /*
             * **The keys of what was submitted, never the values.**
             *
             * This table sits outside RLS and is read by AKOP staff, so
             * recording values would copy a customer's data — and, on the wrong
             * route, a password — out of the tenant that owns it and into a
             * table that nothing filters. The keys say what was touched; the
             * record itself says what it became, in the organization where it
             * belongs.
             */
            $table->json('payload_keys')->nullable();

            $table->string('ip')->nullable();
            $table->string('user_agent')->nullable();

            $table->timestamp('created_at');

            // The two ways this is ever read: everything one agent did, and
            // everything that was done to one organization.
            $table->index(['user_id', 'created_at']);
            $table->index(['organization_id', 'created_at']);

            // The screen reads the log one visit at a time, newest first.
            $table->index(['visit_id', 'created_at']);
        });
    }
};
