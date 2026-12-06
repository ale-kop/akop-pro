<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class WhatsappAccountPolicy
{
    /**
     * Connect a WhatsApp Business through Embedded Signup.
     *
     * It is an administrator's act by the very definition of the role —
     * `UserRole::Admin` describes itself as whoever "manages the organization,
     * the team and the connected numbers". What is at stake is not small: the
     * flow creates the link between the WABA and the organization, subscribes the
     * webhooks and stores the `access_token` the whole rest of the app uses to
     * talk to Meta. Since `ConnectWhatsappAccount` uses `updateOrCreate`,
     * reconnecting rewrites the token and the owner of an account that already
     * exists.
     */
    public function create(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    /**
     * Renew a line already connected through Coexistence — the one thing
     * Embedded Signup still does for the product, since a new number connects
     * through the direct connection (`ConnectWhatsappAccount::guardOnlyRenewals()` holds
     * that on the server).
     *
     * An administrator, as above; or the person who holds a line, renewing it
     * from their own home. The line renewed is still their login handset and
     * nothing else (`guardTheLineIsTheLoginHandset()`), so holding one line
     * reaches no other. A session is enough: every account signs in from its
     * handset, so nobody renewing a line is without one.
     */
    public function renew(User $user): bool
    {
        return $this->create($user) || $user->whatsappNumbers()->exists();
    }

    /**
     * The App Review evidence screen operates the *platform's* credentials
     * (`services.whatsapp.token`), not the customer's: sending a message and
     * creating a template there spends AKOP Pro's assets, not the
     * organization's — so it belongs to AKOP Pro's support, never to an
     * organization's administrator. `EnsureSuperadmin` on the routes already
     * answers 404 to everybody else; this keeps the controller's own check
     * saying the same thing.
     */
    public function manage(User $user): bool
    {
        return $user->isSuperadmin();
    }
}
