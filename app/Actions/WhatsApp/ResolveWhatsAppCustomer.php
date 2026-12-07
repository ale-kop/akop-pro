<?php

namespace App\Actions\WhatsApp;

use App\Enums\CustomerKind;
use App\Enums\CustomerSource;
use App\Enums\ReservedNumber;
use App\Models\Customer;
use App\Models\User;
use App\Support\WhatsApp\PhoneNumber;
use App\Support\WhatsApp\ReservedNumbers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The counterpart of a WhatsApp conversation, as a Customer — unless the
 * counterpart is us. Extracted from `RecordWhatsAppEvent` so the webhook
 * (Coexistence) and the direct connection resolve a number in exactly one way: two copies
 * would drift, and a drift here is a duplicate customer.
 *
 * Null is a real answer here, and the reason is the one hole
 * `ProcessWhatsAppWebhook`'s split structurally cannot cover. That split
 * asks *whose WABA is this event on*, which correctly separates a
 * salesperson writing to AKOP Pro from a customer conversation. It cannot
 * see the case where a salesperson writes to AKOP Pro's number **from the
 * phone connected to their own WABA**: Coexistence echoes that message back
 * on their WABA, so `entry.id` is legitimately theirs, and the counterpart —
 * AKOP Pro's own assistant number — became a customer in their own pipeline,
 * with the whole conversation with the bot imported as history behind it.
 *
 * The question the split cannot answer is asked here instead: not whose
 * WABA, but who is on the other end — and `ReservedNumbers` knows the other
 * two lines that reach a salesperson looking exactly like a lead: a
 * colleague's paired handset and another number of the organization itself.
 *
 * A colleague is not a customer and not nothing either: the conversation is
 * filed as a colleague thread, a `customers` row only its owner sees (README,
 * "Colleague conversations"). The owner is the person whose channel heard
 * it, and a thread is only ever created for a definite one.
 */
class ResolveWhatsAppCustomer
{
    private const NAME_LENGTH = 255;

    /**
     * @param  ?int  $ownerId  the person whose channel heard this conversation — null when nobody definite did
     * @param  callable(): ?int  $sellerId  who a customer created here belongs to; asked only when one is created
     */
    public function handle(string $phone, ?string $name, ?int $ownerId, callable $sellerId): ?Customer
    {
        // The other phone chose it, and the column takes no more.
        $name = $name === null ? null : Str::substr($name, 0, self::NAME_LENGTH);

        $reserved = ReservedNumbers::matching($phone);

        if ($reserved === ReservedNumber::Assistant) {
            return null;
        }

        $whatsappNumber = PhoneNumber::normalize($phone);
        $colleague = $reserved === ReservedNumber::SellerHandset ? $this->colleague($whatsappNumber) : null;

        // Before the organization's numbers and before the colleague check.
        // Somebody who left the team is no longer a `users` row in scope, and
        // under Coexistence their handset is still one of the organization's
        // lines (`RemoveMember` releases the person, not the line): their
        // conversation keeps landing in the thread, rather than in nothing.
        // Removing them converts every thread that can become a customer
        // (`ConvertColleagueThreads`), so what is left here is that case, and
        // a member deleted without `RemoveMember`.
        if ($ownerId && $thread = $this->thread($ownerId, $whatsappNumber, $colleague)) {
            return $thread;
        }

        if ($reserved === ReservedNumber::OrganizationNumber) {
            return null;
        }

        if ($reserved === ReservedNumber::SellerHandset) {
            return $this->newThread($ownerId, $whatsappNumber, $colleague);
        }

        $customer = $this->customer($whatsappNumber);

        if (! $customer) {
            // `createOrFirst`, not `create`: the read above and this write are
            // two statements, and Meta splits one first message into separate
            // deliveries (a text, then its attachment) that two workers can
            // pick up at once. Both find nothing, both insert, and the unique
            // index refuses the second — which is the point of having it, but
            // only if losing the race returns the row the winner wrote instead
            // of failing the job and letting Meta redeliver into the same race.
            $seller = $sellerId();

            return Customer::createOrFirst(
                ['whatsapp_number' => $whatsappNumber],
                [
                    // The same person in both columns, and they answer different
                    // questions: `created_by` is a fact about the past that never
                    // moves, `assigned_to` is who owns the relationship now.
                    //
                    // Leaving the second one null is what this line fixes, and
                    // the bug had no symptom of its own — it was an *absence*
                    // everywhere. `User::customers()`, the dashboard kanban,
                    // `needsFollowUp()`, the calendar's "Minhas" and
                    // `ScanPendingRequests` all filter on `assigned_to`, and
                    // nothing in the application ever wrote it, so every
                    // customer born from a real conversation was invisible on
                    // all of them at once. What made it survive is that seeded
                    // demo customers *are* assigned: the screens were never
                    // empty, they were just never showing anybody real.
                    'created_by' => $seller,
                    'assigned_to' => $seller,
                    'name' => $name ?: '+'.$whatsappNumber,
                    'phone' => $whatsappNumber,
                    'source' => CustomerSource::WhatsApp,
                ],
            );
        }

        // Only promotes the name while the record still has the number in its place.
        $placeholderNames = collect(PhoneNumber::variants($whatsappNumber))
            ->map(fn (string $variant) => '+'.$variant)
            ->all();

        if ($name && in_array($customer->name, $placeholderNames, true)) {
            $customer->update(['name' => $name]);
        }

        return $customer;
    }

    /**
     * The customer — or, for this owner, the colleague thread — this number
     * already is, creating nobody: for what only makes sense about a
     * conversation that exists (a delete, an edit).
     */
    public function find(string $phone, ?int $ownerId): ?Customer
    {
        $whatsappNumber = PhoneNumber::normalize($phone);

        return ($ownerId ? $this->thread($ownerId, $whatsappNumber, $this->colleague($whatsappNumber)) : null)
            ?? $this->customer($whatsappNumber);
    }

    /**
     * Ordered, because the lookup can match more than one row: a pair split
     * across both spellings by the exact-match lookup this replaced. Which of
     * the two Postgres hands back is not defined without this, so the
     * conversation would move between them as the plan changes. The oldest
     * wins — a stable answer, and the row the other should be merged into.
     */
    private function customer(string $whatsappNumber): ?Customer
    {
        return Customer::whereIn('whatsapp_number', PhoneNumber::variants($whatsappNumber))
            ->oldest('id')
            ->first();
    }

    /** The teammate whose paired handset this is, or null. */
    private function colleague(string $whatsappNumber): ?User
    {
        return User::query()->whereIn('whatsapp_number', PhoneNumber::variants($whatsappNumber))->first(['id', 'name']);
    }

    /**
     * The owner's thread with this person — by the person while the number is
     * a teammate's, so a colleague who pairs a new phone stays one
     * conversation, and by the number once it is nobody's, so one who left
     * keeps the thread they had. The number lookup is over both spellings,
     * like every customer lookup: one colleague with and without the ninth
     * digit would otherwise become two threads.
     */
    private function thread(int $ownerId, string $whatsappNumber, ?User $colleague): ?Customer
    {
        return $this->threads($ownerId)
            ->when(
                $colleague,
                fn ($query) => $query->where('colleague_user_id', $colleague->id),
                fn ($query) => $query->whereIn('whatsapp_number', PhoneNumber::variants($whatsappNumber)),
            )
            ->oldest('id')
            ->first();
    }

    private function threads(int $ownerId): Builder
    {
        return Customer::withoutGlobalScope(Customer::THREADS_SCOPE)
            ->where('kind', CustomerKind::Colleague)
            ->where('assigned_to', $ownerId);
    }

    /**
     * A first message between two colleagues. Null for the owner's own number
     * (the "message to myself" chat), and null with no definite owner: the
     * webhook's last resort is the organization's oldest user, and a thread
     * filed under somebody who is not in the conversation is exactly what only
     * the two people in it may see.
     */
    private function newThread(?int $ownerId, string $whatsappNumber, ?User $colleague): ?Customer
    {
        if (! $colleague || $colleague->id === $ownerId) {
            return null;
        }

        if (! $ownerId) {
            Log::info('Colleague conversation with no definite owner, not recorded', ['colleague_user_id' => $colleague->id]);

            return null;
        }

        // The number was somebody else's thread before it was this
        // colleague's: a corporate phone handed on to the next salesperson.
        // That thread keeps its history and lets go of the number, or the
        // unique index below would hand this colleague's messages to it.
        $this->threads($ownerId)
            ->whereIn('whatsapp_number', PhoneNumber::variants($whatsappNumber))
            ->update(['whatsapp_number' => null]);

        // `createOrFirst` on the thread's own unique index, for the race the
        // customer path describes. Past the scope, or losing the race would
        // look the winner up as a customer and find nothing.
        return Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->createOrFirst(
            ['kind' => CustomerKind::Colleague, 'assigned_to' => $ownerId, 'whatsapp_number' => $whatsappNumber],
            [
                'created_by' => $ownerId,
                'colleague_user_id' => $colleague->id,
                // A copy, kept current by `User::booted()` when the colleague
                // renames themselves — never the name their phone announces.
                'name' => $colleague->name,
                'phone' => $whatsappNumber,
                'source' => CustomerSource::WhatsApp,
            ],
        );
    }
}
