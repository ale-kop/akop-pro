<?php

namespace App\View\Components\Organization;

use App\Models\User;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class MemberList extends Component
{
    use Renderable;

    public const SLOT_ID = 'organization-members-slot';

    public Collection $members;

    public function __construct(?Collection $members = null)
    {
        $this->members = $members ?? static::query();
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    /**
     * The number count appears on each person's row — it is the summary of the
     * assignment, and it saves opening the panel just to check.
     *
     * `withAvatar()` is the eager load of the `media` relation: the row shows
     * each member's photo, and without it this would be one query per person.
     */
    public static function query(): Collection
    {
        return User::withCount('whatsappNumbers')
            ->withAvatar()
            ->orderBy('name')
            ->get();
    }

    public function render()
    {
        return view('organization.partials.member-list', ['slotId' => static::SLOT_ID]);
    }
}
