<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A link a line's owner sent so somebody else could read some of their
 * messages with one customer — the one exception to "only the owner reads a
 * message's words" (README, "A message's words are its line owner's").
 *
 * A **bearer credential**, and shaped around what it must not be able to do:
 *
 * - **It holds no text.** `items` is the interaction ids with the SHA-256 of
 *   each one's words as the owner saw them in the preview. The words are read
 *   from `interactions` on every open and shown only while the hash still
 *   matches, so an edit, an "apagar para todos" or a transcript that arrived
 *   later drops the row instead of the link going on showing words its sender
 *   took back. A copy here would also be a second plaintext copy of the
 *   conversation.
 * - **Only the token's hash.** The token itself is shown to the owner once.
 * - **It expires and can be revoked**, and is checked on every request. The
 *   owner being removed or moved ends it too, by the owner no longer being a
 *   live member — no hook in either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // The line's owner who issued it. `users` is soft-deleted, so this
            // fires only on a force delete — and a link whose owner is gone has
            // nobody left whose messages it may show.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Unique globally, not per organization: the link is resolved with
            // no tenant, so the hash has to be the whole key.
            $table->string('token_hash', 64)->unique();

            $table->jsonb('items');

            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            // The owner's own list of live links, on the customer's page.
            $table->index(['customer_id', 'user_id']);
        });

        DB::statement('ALTER TABLE conversation_shares ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON conversation_shares
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
