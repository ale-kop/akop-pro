<?php

namespace App\Actions\Organizations;

use App\Actions\LinkedDevice\EndLinkedDevices;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Removes a member from the organization.
 *
 * `users` uses SoftDeletes, so the FKs' `nullOnDelete` **does not fire** — the
 * row is still there. The numbers have to be released by hand, otherwise they
 * would stay assigned to somebody no longer on the team and no screen would show
 * it. Old interactions keep their `user_id`: that is history, not assignment.
 *
 * The same reasoning reaches one row further, and it is what `releaseIdentity()`
 * is for. `users.email` and `users.whatsapp_number` are **globally** unique, on
 * plain indexes that know nothing about `deleted_at` — so a removed member kept
 * holding both from a row nothing in the product can see. The address could not
 * be used again by anyone, and the handset could never be paired again either:
 * a corporate phone handed to the next salesperson answered `PAREAR` with a
 * 500.
 *
 * Releasing here rather than making the columns nullable keeps the removal a
 * single, ordinary write and leaves the schema alone.
 */
class RemoveMember
{
    public function __construct(
        private readonly EndLinkedDevices $endLinkedDevices,
        private readonly ConvertColleagueThreads $convertThreads,
    ) {}

    public function handle(User $member): void
    {
        $this->guardAgainstLastAdmin($member);

        $this->retire($member);
    }

    /**
     * Removes the only person an organization has, leaving it empty.
     *
     * The one case the last-administrator guard has to let through, and only
     * for a change of organization (`MoveToOrganization`): the person who signed
     * up to try it, or by mistake, and is now joining a real team. Named rather
     * than a flag on `handle()`, so the team screen — where a sole administrator
     * must never empty an organization by clicking *remover* on themselves —
     * cannot reach it by passing the wrong argument, and a search for its name
     * finds every caller.
     *
     * The organization is left standing with its data; deleting it would turn a
     * mistaken move into data loss on the strength of one word in a chat.
     *
     * @throws ValidationException when somebody else is still on the team
     */
    public function retireLastMember(User $member): void
    {
        if (User::whereKeyNot($member->getKey())->exists()) {
            throw ValidationException::withMessages([
                'member' => 'A organização ainda tem outras pessoas na equipe.',
            ]);
        }

        $this->retire($member);
    }

    private function retire(User $member): void
    {
        DB::transaction(function () use ($member) {
            $member->whatsappNumbers()->update(['user_id' => null]);

            // A removed seller's WhatsApp stops entering the organization at the
            // moment of removal, whether or not the sidecar is up to hear it.
            $this->endLinkedDevices->forUser($member, 'member_removed');

            $this->releaseIdentity($member);

            $this->deleteColleagueThreads($member);

            // After `releaseIdentity()`: while the number is still on their
            // account it reads as a teammate's handset and nothing converts.
            $this->convertThreads->handle($member);

            $member->delete();
        });
    }

    /**
     * A colleague thread is its owner's alone, so once the owner is gone it
     * has no reader left: kept, it would be retention nobody can see or
     * delete (README, "Colleague conversations", "When the owner leaves").
     * Through the models, one at a time, so MediaLibrary takes the files; the
     * agenda goes with the row by its foreign key. Threads where this member
     * is the *colleague* belong to their owners and stay, as customers
     * from here on ({@see ConvertColleagueThreads}).
     */
    private function deleteColleagueThreads(User $member): void
    {
        Customer::threadsOf($member)->withTrashed()->get()->each(function (Customer $thread) {
            $thread->interactions()->withTrashed()->get()->each->forceDelete();
            $thread->forceDelete();
        });
    }

    /**
     * Hands back the two globally unique columns.
     *
     * The number simply goes. The address is *parked* rather than erased: the
     * row survives precisely so history stays readable — `interactions.user_id`
     * still points at it — and knowing which person that was is the whole point
     * of keeping it. The name is already there in plain text, so the parked
     * address exposes nothing new.
     *
     * `.invalid` is reserved by RFC 2606 and can never resolve, and the id makes
     * the result unique without depending on the address it was built from.
     */
    private function releaseIdentity(User $member): void
    {
        $suffix = '.removido-'.$member->getKey().'.invalid';

        $member->forceFill([
            // The column is 255: truncate the original rather than let a long
            // address push the suffix — and with it the uniqueness — off the end.
            // With no address there is nothing to release, and a parked suffix
            // on its own would be an address made up from nothing.
            'email' => $member->email === null ? null : Str::limit($member->email, 255 - strlen($suffix), '').$suffix,
            'pending_email' => null,
            'email_confirmation_code' => null,
            'email_confirmation_expires_at' => null,
            'whatsapp_number' => null,
            'whatsapp_verified_at' => null,
            'whatsapp_notices' => false,
            'whatsapp_pairing_code' => null,
            'whatsapp_pairing_expires_at' => null,
        ])->save();
    }

    /**
     * With no admin, nobody can manage the team or the numbers any more.
     */
    private function guardAgainstLastAdmin(User $member): void
    {
        if ($member->role !== UserRole::Admin) {
            return;
        }

        if (! User::admins()->whereKeyNot($member->getKey())->exists()) {
            throw ValidationException::withMessages([
                'member' => 'A organização precisa de pelo menos um administrador.',
            ]);
        }
    }
}
