<?php

namespace App\Http\Controllers\Organization;

use App\Actions\Organizations\IssueJoinLink;
use App\Http\Controllers\Controller;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\View\Components\Organization\JoinLink;

/**
 * The organization's permanent join link — issuing it, rotating it, revoking
 * it.
 *
 * Authorized as a team act (`create` on `User`), not as its own permission: the
 * link does exactly one thing, which is add somebody to the team, so whoever
 * may do that by e-mail may do it by link. A separate ability would be a second
 * answer to a question already answered, and the two would drift.
 */
class JoinLinkController extends Controller
{
    /**
     * Issues the first link, or rotates the current one.
     *
     * One verb for both because they are the same act from the administrator's
     * side — "give me the link that works" — and `IssueJoinLink` revokes
     * whatever it replaces, so there is never a moment with two live codes.
     */
    public function store(IssueJoinLink $issue)
    {
        $this->authorize('create', User::class);

        $issue->handle();

        return response()->json([
            'message' => 'Link novo gerado. O anterior parou de funcionar agora.',
            'title' => 'Link da equipe',
            'type' => 'success',
            'updatableSlots' => [JoinLink::slot()],
        ]);
    }

    /**
     * Turns the link off without replacing it.
     *
     * Separate from rotation because they answer different situations: rotating
     * is what an administrator does when a link has been over-shared, and
     * revoking is what they do when nobody should be joining at all for a
     * while.
     */
    public function destroy(IssueJoinLink $issue)
    {
        $this->authorize('create', User::class);

        $invite = OrganizationInvite::live()->latest('id')->first();

        if ($invite) {
            $issue->revoke($invite);
        }

        return response()->json([
            'message' => 'Link desativado. Ninguém entra por ele até você gerar um novo.',
            'title' => 'Link da equipe',
            'type' => 'success',
            'updatableSlots' => [JoinLink::slot()],
        ]);
    }
}
