<?php

namespace App\View\Components\Profile;

use App\Models\Organization;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * The organization's mark in the bar above the home page: its initials, or its
 * logo once uploaded. A slot so that changing the logo (or going back to the
 * initials) from its own hover
 * control can update in place — a toast, not the reload-driving alert modal
 * that a bare `reload` response would otherwise trigger.
 */
class OrgBrand extends Component
{
    use Renderable;

    public const SLOT_ID = 'org-brand-slot';

    public function __construct(public Organization $organization, public bool $canEdit) {}

    public static function slot(Organization $organization, bool $canEdit): array
    {
        return (new static($organization, $canEdit))->toSlot();
    }

    public function render()
    {
        return view('profile.partials.org-brand', [
            'slotId' => static::SLOT_ID,
            'organization' => $this->organization,
            'canEdit' => $this->canEdit,
        ]);
    }
}
