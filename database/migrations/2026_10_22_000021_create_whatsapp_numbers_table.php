<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A WABA can have several numbers, and AKOP Pro's usage model is precisely one
 * number per salesperson — which is why the number is a table, not a scalar
 * column on `whatsapp_accounts`: there, only the first number returned by the API
 * would exist for the system, the rest could not send, and the messages received
 * through them could not be attributed to anyone.
 *
 * The account is only the WABA (token, subscription, who connected it) and each
 * number is a row here, with the salesperson who answers for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained()->cascadeOnDelete();

            // The salesperson who owns the number: the conversation coming in
            // or going out through here is theirs. Null while nobody has been
            // assigned — the case of a number that showed up in the WABA after
            // the connection.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // The number's identifier on the Cloud API: it is what goes in the
            // send URL (/{phone_number_id}/messages) and what the webhook sends
            // in value.metadata.phone_number_id. Globally unique for the same
            // reason as waba_id — a number lives in exactly one business at Meta,
            // and letting two tenants point at it would send conversations to the
            // wrong side.
            $table->string('phone_number_id')->unique();
            $table->string('display_phone_number')->nullable();
            $table->string('verified_name')->nullable();

            // The connection can drop while the token stays valid — the
            // WhatsApp Business app has to be reopened on the phone every ≤14
            // days, and Meta raises no error when that lapses. So the watch asks
            // "has this number shown a sign of life?": touched by
            // `RecordWhatsAppEvent` on every webhook change, read by
            // `CheckWhatsAppTokens` to flag a number gone quiet.
            $table->timestamp('last_event_at')->nullable();

            $table->timestamps();

            // The organization's and the salesperson's numbers.
            $table->index(['organization_id', 'user_id']);
        });

        DB::statement('ALTER TABLE whatsapp_numbers ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON whatsapp_numbers
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
