<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The lever that ends a person's other sessions without a password to
     * rewrite. `EndRevokedSessions` drops any session signed in before it.
     *
     * Microseconds, unlike every other timestamp in the schema: at the default
     * whole-second precision a session signed in during the same second as the
     * revocation, a moment *before* it, would compare equal and survive. The
     * model writes the fraction (`User::sessionsRevokedAt()`), which Eloquent's
     * date format would otherwise drop before it reached the column.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('sessions_revoked_at', 6)->nullable();
        });
    }
};
