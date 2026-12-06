<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The address a person asked to put on the account, waiting for the code
     * `VerifyEmailAddress` mailed to it (`email_confirmation_code`).
     *
     * A column of its own rather than writing `email` straight away, because
     * `email` is what signs in with a password and what recovery mails: a typo
     * written there would take both away at once, before anybody proved
     * anything. Not unique — two accounts may ask for the same address, and the
     * first to answer its code is the one that gets it.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('pending_email')->nullable();
        });
    }
};
