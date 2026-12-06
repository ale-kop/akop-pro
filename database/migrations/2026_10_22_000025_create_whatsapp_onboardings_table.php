<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A sign-up happening over WhatsApp, mid-conversation.
 *
 * **Outside RLS, and this is the strongest case in the application for it** —
 * stronger than `users`, stronger than `superadmin_audit_log`. Those two are
 * readable across tenants; this one has no tenant *to be outside of*. For most
 * of its life the row predates the organization it will eventually create, so
 * `organization_id` is not merely unset, it does not exist yet. A nullable
 * column under a `tenant_isolation` policy is worse than useless: NULL matches
 * no policy, so the row would be invisible to the very process writing it, and
 * the sign-up would fail by reading its own state back as absent.
 *
 * Once the sign-up completes, `organization_id` and `user_id` are stamped and
 * the row becomes the record of how somebody got in — which channel, which
 * link, how long it took. That is deliberately kept rather than deleted: "this
 * person swears they never signed up" is answered here.
 *
 * **`whatsapp_number` is unique, and it is the primary key in spirit.** One
 * handset is one conversation: WhatsApp has no other thread identifier, and a
 * second row for the same number would mean two half-finished sign-ups racing
 * to answer the same person. Restarting overwrites in place
 * (`StartWhatsappOnboarding`), so a completed row is reused rather than
 * duplicated.
 *
 * The number itself is always Meta's own `from`, normalized — never anything
 * typed. Same reasoning `PairSellerNumber` spells out at length: a Brazilian
 * mobile has two legitimate spellings and only one of them is the one Meta
 * happens to send.
 *
 * `replies_sent` is the cost meter for this table, and it exists because the
 * ordinary one cannot reach here. Every outbound line of a sign-up conversation
 * is a free-form message on AKOP Pro's own number — free until 2026-10-01 and
 * billed at the service rate afterwards. `usage_events` is under RLS and needs
 * an organization, and there is no organization yet by definition, so counting
 * it there is impossible rather than merely inconvenient. Counting it *here*
 * keeps the number that says what sign-up traffic will cost in October, which
 * only exists if it was being counted before then — the same argument
 * `SendAssistantReply` already makes for metering a reply that is free today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_onboardings', function (Blueprint $table) {
            $table->id();

            // Meta's `from`, normalized by PhoneNumber. Unique: one handset,
            // one conversation.
            $table->string('whatsapp_number')->unique();

            // Where the script is. A plain string rather than a Postgres enum,
            // for the reason `whatsapp_signup_sessions.event` gives: a new step
            // should be a deploy, not a migration on a column.
            $table->string('step');

            $table->string('name')->nullable();
            $table->string('email')->nullable();

            // Whether this handset was confirmed as the line the organization
            // actually sells on. A "no" is not a failure — the account is still
            // created and the assistant still answers here — it only means this
            // number is not offered a Coexistence connection.
            $table->boolean('business_number_confirmed')->default(false);

            // Set when the person arrived through an organization's join link
            // rather than starting a company of their own.
            $table->foreignId('organization_invite_id')->nullable()->constrained()->nullOnDelete();

            // The organization this sign-up is for. Known as soon as a join
            // code resolves — completion needs it to enter the tenant and read
            // the invite back — and only at completion for somebody starting a
            // company of their own, which is the case that has no organization
            // to name until it creates one.
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();

            // Stamped at completion, always.

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('completed_at')->nullable();

            // What this conversation has cost, in outbound messages. See the
            // docblock above for why it is not a `usage_events` row.
            $table->unsignedSmallInteger('replies_sent')->default(0);

            // Somebody answering nothing usable, repeatedly. Without a ceiling
            // the script re-prompts forever, which is a billed message per
            // inbound one — an amplifier with a slower clock.
            $table->unsignedSmallInteger('invalid_answers')->default(0);

            // Meta redelivers anything it does not get a 200 for, and the
            // webhook answers 200 before this runs — so a retry replays a
            // message already acted on. On the assistant path
            // `assistant_messages.wa_message_id` is the dedup key; this table
            // is that key for the sign-up path, where a replay would ask the
            // same question twice or, worse, run completion again.
            $table->string('last_wa_message_id')->nullable();

            $table->timestamp('last_message_at')->nullable();

            $table->timestamps();
        });
    }
};
