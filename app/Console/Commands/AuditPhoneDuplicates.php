<?php

namespace App\Console\Commands;

use App\Mail\PhoneDuplicatesFound;
use App\Support\PhoneDuplicates;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Mail;

/**
 * What has to be known before `customers` can carry a unique index on
 * `(organization_id, whatsapp_number)` — and, once it does, the standing check
 * that the guarantee still holds.
 *
 * Read-only. It began as a one-off, and `--mail` is what kept it: once the
 * index exists a same-spelling pair cannot form, and a cross-spelling one is
 * what the variant-aware lookups in `RecordWhatsAppEvent` and
 * `RecordOutboundMessage` prevent — so all three lists are empty *by
 * construction* rather than by luck. That is exactly what makes the weekly run
 * worth having: a row appearing in any of them means one of those guarantees
 * stopped being true, which is a thing code review cannot notice and nothing
 * else in the app would report. It is kept as a command rather than a pasted
 * query because it has to run on a server, against the live database, by
 * somebody who should not be assembling SQL by hand at that moment.
 *
 * **`--mail` writes only when there is something to write.** A weekly "0
 * duplicates" is a message that teaches its reader to filter it, and the
 * thirty-first one — the one that says 1 — is filtered along with the rest.
 * The e-mail is therefore an exception report, the same shape as
 * `whatsapp:check-tokens`. The cost of that choice is that a broken scheduler
 * and a clean database look identical from the inbox, which is why the
 * schedule is registered next to the others in `routes/console.php` rather
 * than being this command's own concern.
 *
 * **The two kinds it separates are not the same problem.** A pair stored under
 * the *same* spelling is what makes `CREATE UNIQUE INDEX` abort — the migration
 * fails halfway and the index is simply not there. A pair split across the two
 * Brazilian spellings is a different string to Postgres, so the index is
 * created without complaint and the two records go on existing side by side.
 * Reporting one number for both would answer the wrong question: "is the
 * migration safe" and "is the data whole" have different answers here.
 *
 * It reads on `pgsql_migrations`, the owner connection. RLS would otherwise
 * show only the reader's own organization and report a clean database by
 * hiding everything — the same reason the support console needs a way across.
 * No `SECURITY DEFINER` function is opened for it: those are for application
 * code paths a policy blocks, and adding one to a write-once migration for a
 * maintenance check would outlive the check by years.
 */
class AuditPhoneDuplicates extends Command
{
    protected $signature = 'akop:phone-duplicates
                            {--mail : Write to akop.ops_email, and only if something was found}';

    protected $description = 'Reports customers and sellers holding the same phone line more than once';

    public function handle(PhoneDuplicates $duplicates): int
    {
        $db = $duplicates->connection();

        $this->components->info('Reading as the owner — RLS would hide every organization but one.');

        $this->identify($db);

        // The queries live in `PhoneDuplicates` because the weekly digest counts
        // the same three lists. A second copy of that SQL would not fail — it
        // would answer "is the data whole" differently in two places.
        $blocking = $duplicates->blocking();
        $split = $duplicates->split();
        $sellers = $duplicates->sellers();

        $this->report('Customers — same spelling twice (blocks the unique index)', $blocking);
        $this->report('Customers — one line split across both spellings (index still applies; records need merging)', $split);
        $this->report('Sellers — one handset paired more than once (assistant commands follow whichever row is oldest)', $sellers);

        $this->newLine();

        $total = $duplicates->customersCarryingANumber();
        $this->line("  Scanned {$total} customers carrying a number.");

        // Kept out of the exit-code decision below, which answers a different
        // question and answers it the same way it always has: SUCCESS here has
        // always meant "the index migration would go through", and a mail
        // failure must not start reading as a blocking pair.
        $reported = $this->option('mail')
            ? $this->notifyOps($blocking, $split, $sellers, (int) $total, $db)
            : true;

        if ($blocking === []) {
            $this->components->info('No same-spelling pair: the unique index can be created.');

            return $reported ? self::SUCCESS : self::FAILURE;
        }

        $this->components->error('A same-spelling pair exists — the index migration would fail. Merge first.');

        return self::FAILURE;
    }

    /**
     * Queues the exception report, and says out loud when it cannot.
     *
     * Returns whether the command did what `--mail` asked of it — which is not
     * the same as whether an e-mail went out. Finding nothing is a success: it
     * is the expected weekly answer and the one thing that must never generate
     * a message.
     *
     * @param  array<int, object>  $blocking
     * @param  array<int, object>  $split
     * @param  array<int, object>  $sellers
     */
    private function notifyOps(array $blocking, array $split, array $sellers, int $total, Connection $db): bool
    {
        $this->newLine();

        if ($blocking === [] && $split === [] && $sellers === []) {
            $this->components->info('Nothing to report — no e-mail sent.');

            return true;
        }

        $to = config('akop.ops_email');

        // The check ran, found something, and has nowhere to say it. Silence
        // here would be indistinguishable from the clean week above, so this
        // fails the command instead: an unreported finding is the one outcome
        // this whole schedule exists to prevent.
        if (blank($to)) {
            $this->components->error('Duplicates found and akop.ops_email is empty — nobody was told. Set AKOP_OPS_EMAIL.');

            return false;
        }

        $config = $db->getConfig();

        // ShouldQueue: this hands the message to the queue, it does not send.
        Mail::to($to)->send(new PhoneDuplicatesFound(
            blocking: $this->forMail($blocking, 'whatsapp_number'),
            split: $this->forMail($split, 'line'),
            sellers: $this->forMail($sellers, 'line'),
            scanned: $total,
            environment: app()->environment(),
            database: $config['database'],
        ));

        $this->components->warn('Duplicates found — report queued for '.$to.'.');

        return true;
    }

    /**
     * Flattens the report rows into strings the e-mail can print directly.
     *
     * PHP and not SQL, and not the Blade view either. `array_agg` comes back as
     * a Postgres array *literal* — the text `{551…,551…}` — which is a shape to
     * unpick rather than a value to render; a view printing it would show the
     * braces to whoever is reading this at 8am on a Monday. Unpicking it here
     * is the same split the support console makes: the database groups, PHP
     * interprets.
     *
     * `trim` + `explode` is enough because every column aggregated here holds
     * digits by definition — ids and phone numbers. Postgres only quotes array
     * elements containing separators or braces, which these cannot.
     *
     * @param  array<int, object>  $rows
     * @return array<int, array<string, string>>
     */
    private function forMail(array $rows, string $lineKey): array
    {
        return array_map(fn (object $row) => [
            'line' => (string) $row->{$lineKey},
            'spellings' => $this->readList($row->spellings ?? ''),
            'organization' => $this->readList($row->organizations ?? (string) $row->organization_id),
            'records' => $this->readList($row->ids),
        ], $rows);
    }

    private function readList(string $literal): string
    {
        return implode(', ', array_filter(explode(',', trim($literal, '{}'))));
    }

    /**
     * Says which database answered, because the whole report does not.
     *
     * Three "none"s and a row count read exactly the same against a laptop's
     * seeded demo data as against production, and the decision they feed is
     * whether to run a migration on live customer records. This report was in
     * fact once pasted from a development machine and nearly taken for the
     * other one; nothing in it could have told the two apart.
     *
     * `username` is on the list rather than implied: with
     * `DB_MIGRATIONS_USERNAME` unset the connection silently falls back to the
     * application user, which owns nothing and is subject to every policy — so
     * it would report a clean database by being shown almost none of it. That
     * is the failure that looks most like success.
     */
    private function identify(Connection $db): void
    {
        $config = $db->getConfig();

        $this->newLine();
        $this->components->twoColumnDetail('Environment', app()->environment());
        $this->components->twoColumnDetail('Host', $config['host'].':'.$config['port']);
        $this->components->twoColumnDetail('Database', $config['database']);
        $this->components->twoColumnDetail('Reading as', $config['username']);
    }

    /**
     * @param  array<int, object>  $rows
     */
    private function report(string $heading, array $rows): void
    {
        $this->newLine();
        $this->line("  <options=bold>{$heading}</>");

        if ($rows === []) {
            $this->line('  <fg=gray>none</>');

            return;
        }

        foreach ($rows as $row) {
            $this->line('  '.json_encode($row, JSON_UNESCAPED_UNICODE));
        }
    }
}
