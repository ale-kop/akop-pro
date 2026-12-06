<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The organization's permanent join link — one code a whole team can be pointed
 * at, instead of one signed e-mail per person.
 *
 * It is a **bearer credential**, and the table is shaped around that being the
 * uncomfortable part. A per-person invitation proves possession of an inbox and
 * dies on use; this proves nothing and does not expire, because a link that
 * expires is a link an administrator has to keep reissuing, which is the chore
 * the feature exists to remove.
 *
 * Three things carry the weight instead:
 *
 * - **Rotation, not expiry.** `revoked_at` is how a leaked link is killed, and
 *   `IssueJoinLink` revokes the old row as it writes the new one, so there is
 *   never more than one live code per organization. History is kept rather than
 *   overwritten: "which link did this person come in through" is the question
 *   asked after something goes wrong.
 * - **The link cannot grant authority.** Joining always produces a
 *   `UserRole::Salesperson`, hard-coded in `JoinOrganization` and deliberately
 *   not a column here. A stored role would make "whoever holds the URL becomes
 *   an administrator" one bad afternoon away, and promotion is already an
 *   explicit act on the team screen.
 * - **The link cannot set a password.** It creates the member the same way
 *   `InviteMember` does — with none at all — so the signed mail is still the
 *   only way one gets chosen. Holding this code gets you into the team list,
 *   never into somebody's session.
 *
 * `join_count` and `last_joined_at` are not statistics. A link quietly being
 * used by people nobody recognises looks exactly like a link nobody is using,
 * unless the number is on the screen next to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // The credential itself. Unique globally, not per organization:
            // resolution happens with no tenant (a public page, a webhook from
            // a stranger's handset), so the code has to be the whole key.
            $table->string('code', 16)->unique();

            // `nullable()` and `nullOnDelete()` are one decision, not two — see
            // AGENTS.md. `users` is soft-deleted, so this fires only on a force
            // delete, which is precisely when a NOT NULL column would abort the
            // parent DELETE with a 23502 instead of releasing the row.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('revoked_at')->nullable();

            $table->unsignedInteger('join_count')->default(0);
            $table->timestamp('last_joined_at')->nullable();

            $table->timestamps();

            // The only query the app makes of this table by hand: the live link
            // for the organization whose screen is open.
            $table->index(['organization_id', 'revoked_at']);
        });

        DB::statement('ALTER TABLE organization_invites ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON organization_invites
            USING (
                organization_id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
