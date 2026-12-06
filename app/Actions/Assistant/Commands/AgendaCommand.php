<?php

namespace App\Actions\Assistant\Commands;

use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\Support\Assistant\Horizon;
use App\Support\Assistant\Reply;

/**
 * "O que eu tenho essa semana?" — and, since it started reading the words,
 * "o que eu tenho amanhã?", "tenho algo na quinta?", "e semana que vem?".
 *
 * The window comes from {@see Horizon}, which reads the phrase in PHP. No model
 * resolves a day here for the reasons `DueDate` sets out, and a phrase nothing
 * recognizes falls back to the week — which is what every one of these
 * questions answered before this existed, so the worst case is the old
 * behaviour rather than a wrong Thursday.
 *
 * **The heading always says which window was answered.** That is not decoration:
 * it is the only way a misread phrase shows up as something other than a
 * shorter list. "Amanhã" printed above three items is checkable; three items on
 * their own are not.
 *
 * The entries themselves still come from `DashboardOverviewService`, the same
 * method the dashboard reads, so the phone and the screen cannot disagree about
 * what is due.
 */
class AgendaCommand implements AssistantCommand
{
    public function __construct(
        private readonly DashboardOverviewService $overview,
    ) {}

    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $horizon = Horizon::read($words);
        $agenda = $this->overview->agendaWithin($seller, $horizon);

        // `done = false` on its own is the whole filter, and it already includes
        // every event: `agenda_entries_events_are_never_done` guarantees one
        // cannot be anything else. Nothing about kinds belongs here.
        $open = $agenda['items']->where('done', false);

        if ($open->isEmpty()) {
            return Reply::compose([
                "*{$horizon->label}*",
                '',
                $agenda['count'] > 0
                    ? 'Tudo concluído. 👏'
                    : 'Você não tem nada marcado.',
            ]);
        }

        return Reply::compose([
            "*{$horizon->label}*",
            '',
            Reply::bullets(
                $open->map(fn (AgendaEntry $entry) => sprintf(
                    '%s%s — %s (%s)',
                    $entry->completable() ? '' : '📅 ',
                    $entry->customer?->name ?? 'sem cliente',
                    $entry->title,
                    // "até" for something with a deadline, a bare moment for
                    // something that simply happens then. Saying "até quinta"
                    // about a meeting reads as a thing you can do early.
                    ($entry->completable() ? 'até ' : '').$entry->whenLabel(),
                ))->all(),
            ),
            // The list is capped, so the count is what stops a busy week from
            // quietly looking like a light one.
            $this->remainder($agenda['count'], $open->count()),
        ]);
    }

    private function remainder(int $total, int $shown): ?string
    {
        $left = $total - $shown;

        return $left > 0 ? "_…e mais {$left}._" : null;
    }
}
