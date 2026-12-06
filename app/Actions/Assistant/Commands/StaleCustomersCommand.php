<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\Support\Assistant\Reply;

/**
 * "Quem está parado?" — the pull version of the 08:00 digest.
 *
 * Same `DashboardOverviewService::needsFollowUp()` behind both, and behind the
 * dashboard strip. Three surfaces, one definition of what "parado" means: a
 * salesperson who asks at 14:00 gets the same list they were sent at 08:00 and
 * the same one the app shows, which is the only way the channel stays
 * trustworthy.
 */
class StaleCustomersCommand implements AssistantCommand
{
    public function __construct(
        private readonly DashboardOverviewService $overview,
    ) {}

    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $stale = $this->overview->needsFollowUp($seller);

        if ($stale['count'] === 0) {
            return 'Nenhum cliente seu está sem contato há mais de uma semana. 👏';
        }

        $lines = [
            '*Sem contato há mais de uma semana*',
            '',
            Reply::bullets(
                $stale['customers']->map(fn (Customer $stale) => $stale->latestInteraction
                    ? "{$stale->name} — desde {$stale->latestInteraction->occurred_at->format('d/m')}"
                    : "{$stale->name} — nunca contatado")->all(),
            ),
        ];

        // `customers` is already capped at five by the service; say so when the
        // count is larger, or the list reads as the whole picture.
        if ($stale['count'] > $stale['customers']->count()) {
            $lines[] = '';
            $lines[] = 'E mais '.($stale['count'] - $stale['customers']->count()).'. Abra o AKOP Pro para ver todos.';
        }

        return Reply::compose($lines);
    }
}
