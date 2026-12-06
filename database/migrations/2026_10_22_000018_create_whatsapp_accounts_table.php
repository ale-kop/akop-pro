<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // Who completed Embedded Signup — becomes the created_by of the
            // customers created from the webhooks.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // The customer's assets at Meta, obtained after Embedded Signup.
            //
            // A WABA belongs to exactly one business at Meta — and webhook
            // routing already assumes it: `RecordWhatsAppEvent` resolves
            // `entry.id` to one organization and that is that. With the WABA
            // repeated across two organizations, the messages would silently go
            // to the older one (the resolver's `ORDER BY id` tie-break), that is,
            // to the wrong tenant. The global unique turns the assumption into an
            // invariant: the second connection fails at connect time, with a
            // clear message.
            $table->string('waba_id')->unique();
            $table->string('business_id')->nullable();

            // The customer's system token — encrypted at rest ('encrypted' cast).
            $table->text('access_token');
            $table->timestamp('token_expires_at')->nullable();

            // Filled in when the app subscribes to the WABA's webhooks.
            $table->timestamp('subscribed_at')->nullable();

            $table->timestamps();
        });

        DB::statement('ALTER TABLE whatsapp_accounts ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON whatsapp_accounts
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
