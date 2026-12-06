<?php

namespace App\View\Components\Profile;

use App\Models\User;
use App\Services\DashboardOverviewService;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * The home's "Agenda da semana" and "Me devem", as a slot: an entry opened from
 * there and finished, edited or deleted in the modal comes back as this list
 * redrawn (`EntryContext`).
 */
class HomeAgenda extends Component
{
    use Renderable;

    public const SLOT_ID = 'home-agenda-slot';

    /** @var array{count: int, items: Collection} */
    public array $weeklyAgenda;

    /** @var array{count: int, items: Collection} */
    public array $owedToMe;

    public function __construct(public User $user, ?array $weeklyAgenda = null, ?array $owedToMe = null)
    {
        $overview = app(DashboardOverviewService::class);

        $this->weeklyAgenda = $weeklyAgenda ?? $overview->weeklyAgenda($user);
        $this->owedToMe = $owedToMe ?? $overview->owedToMe($user);
    }

    public static function slot(User $user): array
    {
        return (new static($user))->toSlot();
    }

    public function render()
    {
        return view('profile.partials.home-agenda', ['slotId' => static::SLOT_ID]);
    }
}
