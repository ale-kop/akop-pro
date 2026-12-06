<?php

namespace App\View\Components\Organization;

use App\Models\OrganizationInvite;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

class JoinLink extends Component
{
    use Renderable;

    public const SLOT_ID = 'organization-join-link-slot';

    public ?OrganizationInvite $invite;

    public function __construct(?OrganizationInvite $invite = null)
    {
        $this->invite = $invite ?? static::query();
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    /**
     * The organization's live link, or null when it has never issued one.
     *
     * Deliberately does **not** mint one on render. A join link is a bearer
     * credential: an organization that has never shared one should not have one
     * sitting in its row waiting to leak, and rendering a page is not somebody
     * asking for a credential. The button on this card is what asks, through
     * `IssueJoinLink::handle()`.
     */
    public static function query(): ?OrganizationInvite
    {
        return OrganizationInvite::live()->with('createdBy')->latest('id')->first();
    }

    public function render()
    {
        return view('organization.partials.join-link', [
            'slotId' => static::SLOT_ID,
            'issueRoute' => route('organization.join-link.store'),
            'revokeRoute' => route('organization.join-link.destroy'),
        ]);
    }
}
