<?php

namespace App\Enums;

/**
 * Whose week the calendar is showing.
 *
 * "Mine" means the customers assigned to the salesperson — the same rule
 * `DashboardOverviewService::weeklyAgenda()` uses, and it has to stay the same
 * rule, because the calendar is what the dashboard's "Tarefas da semana" links
 * to. A board that quietly showed a different set than the preview it was
 * opened from would read as data going missing.
 *
 * "Team" is the whole organization. It needs no extra filtering to be safe: the
 * global scope and RLS already answer "which organization", so this only ever
 * widens from one salesperson to the tenant, never past it.
 */
enum CalendarScope: string
{
    case Mine = 'mine';

    case Team = 'team';

    public function label(): string
    {
        return match ($this) {
            self::Mine => 'Minhas',
            self::Team => 'Equipe',
        };
    }

    /**
     * Read from a query string, so an unknown value is somebody editing the URL
     * rather than a bug — it falls back to the narrower of the two.
     */
    public static function fromRequest(mixed $value): self
    {
        return self::tryFrom((string) $value) ?? self::Mine;
    }
}
