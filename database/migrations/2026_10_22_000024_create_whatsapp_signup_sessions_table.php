<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Embedded Signup session events.
 *
 * Meta requires "Embedded Signup with session logging" to unlock Coexistence:
 * every step of the popup — completion, abandonment and error — arrives through
 * postMessage and has to be recorded. This table is that record, and it is what
 * the App Review reviewer expects to find.
 *
 * It also serves support: when a customer says "I could not connect", the
 * `current_step` of the CANCEL event says which screen they stopped on —
 * something no log of ours would know, because the popup is hosted by Meta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_signup_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // Who had the popup open. Unlike whatsapp_accounts, here the
            // session exists even when the signup fails and no account is ever
            // created.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // The session id at Meta — it is what their support uses to locate
            // the attempt. Not unique: the several events of one session share
            // the id, and the timeline is precisely the value.
            $table->string('session_id')->nullable()->index();

            // FINISH, CANCEL, ERROR and, in Coexistence,
            // FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING. A raw string on purpose:
            // Meta adds events without warning, and an enum on the column would
            // turn novelty into a write error.
            $table->string('event');
            $table->string('current_step')->nullable();

            // The assets the completion event returns. They live here as well
            // as in whatsapp_accounts because the session is the proof of origin:
            // it is what distinguishes a number coming from the phone app
            // (Coexistence) from one registered directly on the Cloud API.
            $table->string('waba_id')->nullable();
            $table->string('phone_number_id')->nullable();
            $table->string('business_id')->nullable();

            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            // The whole event, as it arrived. A new field from Meta is not lost
            // while nobody has written the matching column.
            $table->jsonb('payload')->nullable();

            $table->timestamps();
        });

        DB::statement('ALTER TABLE whatsapp_signup_sessions ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON whatsapp_signup_sessions
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
