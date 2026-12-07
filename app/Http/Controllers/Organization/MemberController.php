<?php

namespace App\Http\Controllers\Organization;

use App\Actions\Organizations\RemoveMember;
use App\Actions\Organizations\UpdateMember;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\UpdateMemberRequest;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\View\Components\Organization\MemberList;
use App\View\Components\Organization\NumberList;

/**
 * The organization's team — the salespeople who answer for the numbers.
 *
 * Nobody is created here. Every account is born from a handset, and people
 * join through the organization's link (`JoinLinkController`), as salespeople;
 * this manages them once they are in — the role and the removal.
 */
class MemberController extends Controller
{
    public function editPanel(User $member)
    {
        $this->authorize('manage', $member);

        return response()->json([
            'content' => view('organization.panels.member', [
                'member' => $member->loadCount('whatsappNumbers'),
                // Read beside the lines: a member on the direct connection has no
                // `whatsapp_numbers` row, and the panel would tell them to connect.
                'linkedDevice' => WhatsappLinkedDevice::live()->where('user_id', $member->id)->latest('id')->first(),
                'roles' => UserRole::options(),
            ])->render(),
        ]);
    }

    public function update(UpdateMemberRequest $request, User $member, UpdateMember $update)
    {
        $this->authorize('manage', $member);

        $asked = $update->handle($member, $request->validated());

        return response()->json([
            'message' => $asked === null
                ? 'Integrante atualizado.'
                : 'Integrante atualizado. Enviamos um código para '.$asked.': o e-mail só muda quando a pessoa digitar o código na conta dela.',
            'title' => 'Equipe',
            'updatableSlots' => [MemberList::slot(), NumberList::slot()],
            'closeSidePanel' => true,
        ]);
    }

    /**
     * Removing releases that person's numbers — see RemoveMember. That is why
     * the number list is refreshed too.
     */
    public function destroy(User $member, RemoveMember $remove)
    {
        $this->authorize('delete', $member);

        $remove->handle($member);

        return response()->json([
            'message' => $member->name.' saiu da equipe.',
            'title' => 'Equipe',
            'updatableSlots' => [MemberList::slot(), NumberList::slot()],
            'closeSidePanel' => true,
        ]);
    }
}
