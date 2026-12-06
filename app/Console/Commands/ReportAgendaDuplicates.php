<?php

namespace App\Console\Commands;

use App\Mail\AgendaDuplicatesFound;
use App\Models\AgendaEntry;
use App\Models\User;
use App\Support\Tenancy;
use App\View\Components\Customers\Agenda;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * The week's readings that looked like something already on the agenda.
 *
 * `RecordPendingRequests` re-reads a negotiation every time it falls quiet, so
 * the same commitment is extracted again and again, worded differently on each
 * pass. It can now tell when that has happened — by a text measure, by the
 * model's own answer and by the source message. A sentence it already read is
 * not written again (`RecordPendingRequests::rereads()`), and neither is a
 * commitment still waiting on the agenda (`stillWaiting()`); what is left — a
 * new message about something already finished or thrown away — is written and
 * marked, because a flagged row is a question somebody can answer.
 *
 * This is what asks the question out loud. Without it the flag is only ever
 * seen by somebody who happens to open that customer's screen, and the two
 * answers it exists to collect — "yes, the same thing" and "no, they are
 * different" — are exactly what says whether the threshold is right.
 *
 * **It writes only when there is something to write**, the same shape as
 * `akop:phone-duplicates --mail` and `whatsapp:check-tokens`. Most weeks a
 * salesperson gets nothing; a weekly "0 repetições" is a message that teaches
 * its reader to filter it, and the one that says 3 is filtered with the rest.
 *
 * **It goes to the salesperson, not to `akop.ops_email`.** An agenda title is
 * the customer's data — "Enviar a proposta revisada ao Marcos" names a person —
 * and an unfiltered inbox read by AKOP staff is the one place this codebase
 * refuses to copy tenant values into, the same rule `superadmin_audit_log`
 * follows by storing keys and never values. In the salesperson's own inbox it
 * is their own data, and they are also the only person who can answer.
 */
class ReportAgendaDuplicates extends Command
{
    /**
     * How far back a report reaches.
     *
     * One week, matching the cadence, and deliberately **not** "everything
     * still unanswered". A flag nobody acted on would otherwise come back every
     * Monday for as long as it stood, which is how a report stops being opened
     * — and it is not lost by being left out: the row is on the customer's
     * screen either way, saying the same thing, for as long as it is there.
     */
    public const REPORT_DAYS = 7;

    protected $signature = 'assistant:duplicate-report
                            {--dry-run : Print what would be sent, without sending anything}';

    protected $description = 'Asks each salesperson about the week\'s readings that looked like repeats';

    public function handle(): int
    {
        $sent = 0;

        // The scheduler has no tenant, and `users` is deliberately outside RLS
        // (README, "Why `users` is left out"), so this needs the named global
        // scope removed and no SECURITY DEFINER function. Never
        // `withoutGlobalScopes()`, which would also drop SoftDeletingScope and
        // mail people who have left the company.
        $sellers = User::withoutGlobalScope('organization')
            ->whereNotNull('organization_id')
            // lazyById rather than cursor: each iteration enters and leaves a
            // tenant, which mutates connection state through `set_config`, and
            // a cursor held open across that is asking for trouble.
            ->lazyById();

        foreach ($sellers as $seller) {
            // Not optional: `set_config` is session-scoped and does not roll
            // back, so a tenant left standing is inherited by the next
            // salesperson in this loop — and they belong to another company.
            $sent += Tenancy::runFor($seller->organization_id, fn () => $this->reportTo($seller)) ? 1 : 0;
        }

        $this->info("Repetições: {$sent} vendedor(es) com algo a confirmar.");

        return self::SUCCESS;
    }

    private function reportTo(User $seller): bool
    {
        // Nowhere to send it. An address nobody verified receives nothing,
        // and this report is a nudge, not an alarm — skipping is the whole
        // degradation.
        if ($seller->mailableAddress() === null) {
            return false;
        }

        $flagged = $this->flaggedFor($seller);

        if ($flagged->isEmpty()) {
            return false;
        }

        // Flattened to strings here, inside the tenant, and never handed to the
        // Mailable as models. The mail is queued and the worker has no tenant,
        // so `SerializesModels` would restore an `AgendaEntry` under RLS and
        // find nothing — the same reason `PhoneDuplicatesFound` carries
        // scalars.
        $rows = $flagged->map(fn (AgendaEntry $entry) => [
            'customer' => $entry->customer?->name ?? 'sem cliente',
            'title' => $entry->title,
            'repeats' => $entry->duplicateOf?->title ?? '—',
            'when' => $entry->whenLabel() ?? 'sem data',
            'url' => route('customers.show', $entry->customer_id).'#'.Agenda::SLOT_ID,
        ])->all();

        if ($this->option('dry-run')) {
            $this->line("  [{$seller->organization_id}] {$seller->name} <{$seller->mailableAddress()}>: ".count($rows).' repetição(ões)');

            foreach ($rows as $row) {
                $this->line("      {$row['customer']}: {$row['title']}  ←  {$row['repeats']}");
            }

            return true;
        }

        Mail::to($seller->mailableAddress())->send(new AgendaDuplicatesFound(
            sellerName: $seller->name,
            rows: $rows,
            days: self::REPORT_DAYS,
            environment: app()->environment(),
        ));

        return true;
    }

    /**
     * @return Collection<int, AgendaEntry>
     */
    private function flaggedFor(User $seller): Collection
    {
        return AgendaEntry::whereNotNull('duplicate_of_id')
            ->whereHas('customer', fn ($query) => $query->where('assigned_to', $seller->id))
            // A ticked-off entry has already been answered in the way that
            // matters, and asking about it afterwards is asking somebody to
            // review work they finished.
            ->where('done', false)
            ->where('created_at', '>', now()->subDays(self::REPORT_DAYS))
            ->with([
                'customer:id,name',
                // `withTrashed`, because the entry this restates may have been
                // thrown away in the meantime — and that is the case most worth
                // naming, not least worth it: the flagged row is then the only
                // copy left and is being kept off the digest by a pointer to
                // something that no longer exists.
                'duplicateOf' => fn ($query) => $query->withTrashed()->select('id', 'title'),
            ])
            ->inAgendaOrder()
            ->get();
    }
}
