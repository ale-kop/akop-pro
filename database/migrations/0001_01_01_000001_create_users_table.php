<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deliberately **outside RLS** — authentication reads this table before any
     * organization is known. The README's "Why `users` is left out" is the
     * study behind that.
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('role')->default('salesperson');
            $table->string('name');

            // Unique on LOWER(email), below — never on the raw column. The
            // mutator lowercases what a model is given; a raw-value constraint
            // would still let two casings of one address in through anything
            // that skips the model.
            $table->string('email');
            $table->json('preferences')->nullable();
            $table->timestamp('email_verified_at')->nullable();

            // Nullable, and the absence *is* the pending invitation: a member is
            // created with no password and chooses one through the signed link.
            $table->string('password')->nullable();
            $table->rememberToken();

            // The seller's own WhatsApp, where AKOP Pro sends notices and reads
            // commands. Globally unique on purpose: this column is the identity
            // the webhook resolves *before* it knows the tenant, so a number
            // shared by two organizations would answer as the wrong seller.
            // Nullable, and Postgres lets a unique index hold many NULLs — every
            // seller who has not paired yet sits in that state.
            $table->string('whatsapp_number')->nullable()->unique();
            $table->timestamp('whatsapp_verified_at')->nullable();
            $table->boolean('whatsapp_notices')->default(false);

            // Pairing is inbound: the seller sends "PAREAR <code>" to AKOP Pro's
            // number, which proves possession and opens the 24h window at the
            // same time. The code lives here rather than in a table of its own —
            // the same reasoning as the invitation, where the absent password is
            // the pending state.
            $table->string('whatsapp_pairing_code')->nullable()->index();
            $table->timestamp('whatsapp_pairing_expires_at')->nullable();

            // AKOP Pro's own support role. Written only by `akop:superadmin` and
            // absent from `User::$fillable`; the e-mail domain is a second
            // condition checked in `User::isSuperadmin()`, never the first.
            $table->boolean('is_superadmin')->default(false);

            // Opt-in, and only meaningful alongside a verified number:
            // `User::wantsWhatsappTwoFactor()` requires both, so a paired
            // number being dropped cannot leave somebody locked out of their
            // own account by a factor they can no longer answer.
            $table->boolean('whatsapp_two_factor')->default(false);
            $table->string('whatsapp_login_code', 8)->nullable();
            $table->timestamp('whatsapp_login_expires_at')->nullable();

            // Stamped by the webhook when the code comes back, read by the
            // browser that is polling. Two columns rather than clearing the
            // code on confirmation: the poll has to prove it is asking about
            // *its* challenge, and the code is the only handle it holds.
            $table->timestamp('whatsapp_login_confirmed_at')->nullable();

            // A WhatsApp sign-up's e-mail, proved by a code. The expiry doubles
            // as the deadline: past it with no confirmation,
            // `User::needsEmailConfirmation()` starts refusing the assistant.
            $table->string('email_confirmation_code', 8)->nullable();
            $table->timestamp('email_confirmation_expires_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // List/filter users by role within an org
            $table->index(['organization_id', 'role']);

            // The lookup the webhook makes with no tenant and no user in hand:
            // a live login challenge, by its code.
            $table->index('whatsapp_login_code');
        });

        DB::statement('CREATE UNIQUE INDEX users_email_unique ON users (LOWER(email))');

        Schema::table('organizations', function (Blueprint $table) {
            $table->foreign('import_whatsapp_history_decided_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }
};
