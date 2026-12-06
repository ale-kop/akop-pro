<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * From here on an address is used for nothing until it is verified
     * (`User::mailableAddress()`), and recovery is one of the things it would
     * stop being used for. This keeps it working for the accounts it already
     * worked for, once.
     *
     * The criterion is positive: an account that has a password. That password
     * was set either through a mailed link — a proven inbox — or through the web
     * sign-up, an address nobody proved that recovery has trusted since day one.
     * The second is a gap this does not widen.
     *
     * `created_at` rather than now: the trust dates from when the account began,
     * and a date that reads as "everybody verified today" would be a fact
     * nobody established.
     */
    public function up(): void
    {
        DB::table('users')
            ->whereNotNull('password')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => DB::raw('created_at')]);
    }
};
