<?php

namespace App\Actions\Organizations;

use App\Enums\CustomerKind;
use App\Models\Customer;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;
use App\Support\WhatsApp\ReservedNumbers;
use Illuminate\Support\Facades\DB;

/**
 * Turns the conversations other people had with somebody who has left the team
 * into conversations with a customer, which is what that person now is
 * (README, "Colleague conversations", "When the colleague leaves").
 *
 * A thread exists because the other end was a teammate. Once they are not, the
 * word "colleague" is false, and what it costs is not cosmetic: a thread is
 * found *first* by the resolver, so every later message from that number would
 * keep landing in a private thread, where no pipeline, conversation read or
 * follow-up ever reads it, while the person is by then somebody the team might
 * sell to.
 *
 * - **A customer already has the number: the thread is merged into it.** The
 *   partial unique index allows one customer per number, and the oldest is the
 *   row every lookup answers with (`ResolveWhatsAppCustomer::customer()`), so
 *   that is where the history goes. Messages and entries move; nothing is
 *   copied, and the thread row goes.
 * - **Otherwise the thread itself becomes the customer**, owned by whoever
 *   owned the thread. When two owners had a thread with the same person, the
 *   second one finds the first one's customer and merges into it.
 * - **A number that is still somebody's is left alone**: an organization line
 *   (Coexistence leaves the line standing when the person goes) or another
 *   teammate's handset. The resolver refuses those as customers, so a customer
 *   made of one would receive nothing, and the thread keeps filing the
 *   conversation as it always did.
 *
 * Moving a message does not change who may read its words: that is its
 * `user_id`, the line's owner, and nothing here writes it.
 *
 * Runs inside `RemoveMember`'s transaction, after the member's number was
 * released (or it would match as a teammate's handset), and once more as a
 * sweep over the members who left before this existed.
 */
class ConvertColleagueThreads
{
    /**
     * @return int how many threads stopped being threads
     */
    public function handle(User $member): int
    {
        $converted = 0;

        $threads = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)
            ->where('kind', CustomerKind::Colleague)
            ->where('colleague_user_id', $member->getKey())
            ->oldest('id')
            ->get();

        foreach ($threads as $thread) {
            if ($thread->whatsapp_number !== null && ReservedNumbers::matching($thread->whatsapp_number) !== null) {
                continue;
            }

            $existing = $thread->whatsapp_number === null ? null : Customer::query()
                ->whereIn('whatsapp_number', PhoneNumber::variants($thread->whatsapp_number))
                ->oldest('id')
                ->first();

            $existing ? $this->mergeInto($existing, $thread) : $this->become($thread);

            $converted++;
        }

        return $converted;
    }

    /**
     * Every member who left with a thread still naming them, in every
     * organization: the one-shot for what `RemoveMember` did not do yet.
     *
     * The criterion is positive — a thread whose colleague is a removed
     * account — so it finds nothing once it has run, and running it again is
     * harmless. The discovery reads on the default connection, which is the
     * owner's when this runs from a migration (`migrate --database=…`) and so
     * bypasses RLS: `users` is outside it, `customers` is not, and it has to see
     * every organization. The writes enter each organization the usual way.
     *
     * @return int how many threads stopped being threads
     */
    public function forEveryoneWhoLeft(): int
    {
        $left = DB::table('customers')
            ->join('users', 'users.id', '=', 'customers.colleague_user_id')
            ->where('customers.kind', CustomerKind::Colleague->value)
            ->whereNull('customers.deleted_at')
            ->whereNotNull('users.deleted_at')
            ->distinct()
            ->get(['customers.organization_id', 'users.id as user_id']);

        $converted = 0;

        foreach ($left as $row) {
            $converted += Tenancy::runFor(
                $row->organization_id,
                fn () => $this->handle(User::withoutGlobalScopes()->withTrashed()->findOrFail($row->user_id)),
            );
        }

        return $converted;
    }

    private function become(Customer $thread): void
    {
        $thread->forceFill(['kind' => CustomerKind::Customer, 'colleague_user_id' => null])->save();
    }

    private function mergeInto(Customer $customer, Customer $thread): void
    {
        $thread->interactions()->withTrashed()->update(['customer_id' => $customer->getKey()]);
        $thread->agendaEntries()->withTrashed()->update(['customer_id' => $customer->getKey()]);

        $thread->forceDelete();
    }
}
