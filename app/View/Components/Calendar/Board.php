<?php

namespace App\View\Components\Calendar;

use App\Enums\CalendarScope;
use App\Models\User;
use App\Services\CalendarService;
use App\Support\Week;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * The seven day columns, as an updatable slot.
 *
 * **The navigator is inside the slot, and that is the fix for a real bug.** It
 * started outside: only the columns were replaced, so after the first arrow
 * click the label went on naming the previous week and — worse — each arrow
 * still carried the week it had been rendered with. A second click re-requested
 * the week already on screen, and the page looked frozen while the network tab
 * showed a perfectly good 200.
 *
 * Anything whose value is derived from the week on screen has to re-render with
 * it. That is the whole rule, and splitting it across a slot boundary is how it
 * gets broken again.
 */
class Board extends Component
{
    use Renderable;

    public const SLOT_ID = 'calendar-board-slot';

    public Collection $days;

    /** What is past its day and not finished — only with the current week. */
    public Collection $overdue;

    public function __construct(
        public User $user,
        public Week $week,
        public CalendarScope $scope,
        ?Collection $days = null,
    ) {
        $days ??= static::query($user, $week, $scope);
        $this->overdue = $week->isCurrent() ? app(CalendarService::class)->overdue($user, $scope) : collect();

        // An overdue task shows once, in "Atrasadas", rather than also on the
        // past day of this week it was due.
        $owed = $this->overdue->pluck('id');
        $this->days = $days->map(fn (array $day) => [...$day, 'entries' => $day['entries']->reject(fn ($entry) => $owed->contains($entry->id))->values()]);
    }

    public static function slot(User $user, Week $week, CalendarScope $scope): array
    {
        return (new static($user, $week, $scope))->toSlot();
    }

    public static function query(User $user, Week $week, CalendarScope $scope): Collection
    {
        return app(CalendarService::class)->week($user, $week, $scope);
    }

    public function render()
    {
        return view('calendar.partials.board', ['slotId' => static::SLOT_ID]);
    }
}
