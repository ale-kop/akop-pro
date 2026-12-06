<?php

namespace App\Console\Commands;

use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use App\Models\FollowUpAnswer;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * How the home's questions are being answered: per kind of question, how many
 * were taken, put off, turned down, or answered and then taken back.
 *
 * It is the evidence for the next step the home is heading towards — AKOP Pro
 * doing the thing itself instead of asking. A question that is accepted almost
 * every time is a candidate for that; one that is dismissed or undone is a
 * question that is wrong, and acting on it alone would be wrong more often.
 *
 * Every organization is entered in turn, the way `RepriceUsageEvents` does it:
 * `follow_up_answers` is under RLS and a command has no tenant, so a plain query
 * would count nothing and print a table of zeros. The organization list comes
 * from `akop_organizations()`, the door the support console already uses —
 * deliberately not a new SECURITY DEFINER aggregate, which would be a second
 * hole in the policy for a report one person reads.
 */
class FollowUpReport extends Command
{
    protected $signature = 'akop:follow-up-report
                            {--days=30 : How far back to count}';

    protected $description = 'Counts how the home\'s follow-up questions were answered, per kind of question';

    public function handle(): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $counts = [];

        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            // A long closure, not `fn ()`: an arrow function captures by value,
            // so the counts would be added to a copy and the report would read
            // as a month nobody answered anything.
            Tenancy::runFor((int) $organization->id, function () use (&$counts, $since) {
                FollowUpAnswer::query()
                    ->where('created_at', '>=', $since)
                    ->get(['signal', 'action', 'undone_at'])
                    ->each(function (FollowUpAnswer $answer) use (&$counts) {
                        $column = $answer->undone_at ? 'undone' : $answer->action->outcome();
                        $counts[$answer->signal->value][$column] = ($counts[$answer->signal->value][$column] ?? 0) + 1;
                    });
            });
        }

        $this->table(
            // "Esperar (leitura)" last and apart: it is a reading's verdict, not
            // something a person pressed, and adding it to the four would make
            // the questions look more answered than they were.
            ['Pergunta', 'Aceitas', 'Adiadas', 'Dispensadas', 'Desfeitas', 'Esperar (leitura)'],
            collect(FollowUpSignal::cases())->map(fn (FollowUpSignal $signal) => [
                $signal->value,
                $counts[$signal->value]['accepted'] ?? 0,
                $counts[$signal->value]['snoozed'] ?? 0,
                $counts[$signal->value]['dismissed'] ?? 0,
                $counts[$signal->value]['undone'] ?? 0,
                $counts[$signal->value]['waited'] ?? 0,
            ])->all(),
        );

        $this->line('Desde '.$since->format('d/m/Y').'. "Aceitas": '.implode(', ', array_map(
            fn (FollowUpAction $action) => $action->value,
            array_filter(FollowUpAction::cases(), fn (FollowUpAction $action) => $action->outcome() === 'accepted'),
        )).'.');

        return self::SUCCESS;
    }
}
