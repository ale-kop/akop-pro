<?php

namespace App\Policies;

use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\User;

class CustomerPolicy
{
    /**
     * The tenant is already guaranteed by the global scope and RLS, but the
     * explicit check avoids depending on that in a route that receives the
     * customer id straight from the URL.
     */
    public function update(User $user, Customer $customer): bool
    {
        return $this->reaches($user, $customer);
    }

    /**
     * Reading a customer's record.
     *
     * Org-wide, the same as `update()` and the same as every screen in the app:
     * a colleague's customer is visible, because that is what a shared pipeline
     * means. The check exists anyway because the WhatsApp assistant resolves a
     * customer from a *name a person typed into a chat*, with no route binding
     * and no session in front of it — the one place where relying on the tenant
     * being right is relying on something set several layers away.
     */
    public function view(User $user, Customer $customer): bool
    {
        return $this->reaches($user, $customer);
    }

    /**
     * Treating the record as somebody being sold to: the recommendation and
     * the conversation read (both paid model calls), highlights, negócios,
     * follow-ups, the registration fields and the company. A colleague thread has a timeline, an agenda and
     * nothing else, and hiding the panels is not enough while the routes
     * answer.
     */
    public function sell(User $user, Customer $customer): bool
    {
        return ! $customer->isColleagueThread() && $this->reaches($user, $customer);
    }

    /**
     * Issuing a link to a selection of one's own messages with this customer
     * (`ConversationSharing`) — the one way somebody else reads a message's
     * words.
     *
     * Only for somebody who owns at least one WhatsApp row here: there is
     * nothing else they could share, and the role, the assignment and a
     * support visit make nobody an owner (`Interaction::textVisibleTo()`).
     * Never a colleague thread in this version: it is its owner's alone by
     * design, and a link would be a second door into it.
     */
    public function share(User $user, Customer $customer): bool
    {
        return ! $customer->isColleagueThread()
            && $this->reaches($user, $customer)
            && $customer->interactions()
                ->where('type', InteractionType::WhatsApp)
                ->where('user_id', $user->id)
                ->exists();
    }

    /**
     * A colleague thread is its owner's and nobody else's — not the
     * administrator's, not a support visit's (README,
     * "Colleague conversations", decision 1). Everything else is org-wide.
     */
    private function reaches(User $user, Customer $customer): bool
    {
        if ($customer->isColleagueThread()) {
            return $customer->assigned_to === $user->id
                && $user->organization_id === $customer->organization_id;
        }

        return $user->actsFor($customer->organization_id);
    }
}
