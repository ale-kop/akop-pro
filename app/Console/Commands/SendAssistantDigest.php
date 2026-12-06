<?php

namespace App\Console\Commands;

use App\Actions\Assistant\NotifySeller;
use App\Enums\AgendaEntryKind;
use App\Enums\AssistantNotice;
use App\Models\AgendaEntry;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The morning digest: what today asks of you.
 *
 * It used to be "you have 4 customers with no contact for over a week", and the
 * change is the point of this whole feature rather than a rewording. That
 * message was true, unactionable, and nearly identical every morning — a
 * customer stale for twenty days is stale again tomorrow — so it trained its
 * readers to leave it unopened, which is the worst thing that can happen to the
 * one channel the product has for saying something urgent. The staleness read
 * has not gone anywhere: it is on the dashboard, and "quem está parado?"
 * answers it on demand.
 *
 * What replaced it changes every day by construction, because half of it is
 * written by `assistant:scan-pending-requests` overnight: a customer asked for
 * something on Tuesday afternoon, nobody answered, and by seven on Wednesday it
 * is a line in this message.
 *
 * It reads `DashboardOverviewService::todayAgenda()`, the same method the
 * screens read, so the digest can never disagree with what the app shows when
 * the salesperson opens it.
 */
class SendAssistantDigest extends Command
{
    /**
     * How much of a title and of a customer's name reach the message.
     *
     * Two reasons, and the second is the one with teeth. A title is read in a
     * notification preview on a locked phone, where anything past a line is
     * gone anyway — and `agenda_entries.title` allows 255, which the
     * conversation scan actually uses, since a model asked for an imperative
     * sentence writes one.
     *
     * **Meta refuses a body parameter over 1024 characters**, and
     * `SendWhatsAppTemplate::sanitize()` does not check length — so the refusal
     * would arrive from the Graph API as a generic error, hours later, and cost
     * that salesperson their whole digest. Each entry is a parameter of its
     * own, so these caps bound one at roughly 70 + 40 + 15, far below it.
     */
    private const TITLE_CHARS = 70;

    private const NAME_CHARS = 40;

    protected $signature = 'assistant:daily-digest
                            {--dry-run : Print what would be sent, without sending anything}';

    protected $description = "Sends each salesperson today's agenda over WhatsApp";

    public function handle(DashboardOverviewService $overview, NotifySeller $notify): int
    {
        $sent = 0;
        $skipped = 0;

        // Runs in the scheduler, with no tenant. `users` is deliberately outside
        // RLS (README, "Why `users` is left out"), so this cross-organization
        // read needs no SECURITY DEFINER function — only the named global scope
        // removed. Never `withoutGlobalScopes()`, which would also drop
        // SoftDeletingScope and mail people who left the company.
        $sellers = User::withoutGlobalScope('organization')
            ->whatsappVerified()
            ->where('whatsapp_notices', true)
            // lazyById and not cursor: each iteration enters and leaves a
            // tenant, which mutates connection state (`set_config`). A cursor
            // held open across that is asking for trouble; chunked queries are
            // issued fresh, between tenants, with nothing in flight.
            ->lazyById();

        foreach ($sellers as $seller) {
            // Not optional, and not decoration: `set_config` is session-scoped
            // and does not roll back, so a tenant left standing is inherited by
            // the next salesperson in the loop — and they belong to another
            // company. `runFor` is what guarantees the exit.
            Tenancy::runFor(
                $seller->organization_id,
                fn () => $this->digestFor($seller, $overview, $notify) ? $sent++ : $skipped++,
            );
        }

        $this->info("Digest: {$sent} enviado(s), {$skipped} sem nada a dizer.");

        return self::SUCCESS;
    }

    private function digestFor(User $seller, DashboardOverviewService $overview, NotifySeller $notify): bool
    {
        $today = $overview->todayAgenda($seller);

        // Silence is the correct output here. A digest saying "nothing to
        // report" is a message that trains people to ignore the channel, and
        // the channel's whole value is that it only speaks when it matters.
        if ($today->isEmpty()) {
            return false;
        }

        $named = $today->take(AssistantNotice::AGENDA_NAMED)
            ->map(fn (AgendaEntry $entry) => Str::squish($this->describe($entry)))
            ->values()
            ->all();

        $rest = $today->count() - count($named);

        // One parameter per line of the template `agendaTemplate()` picks for
        // this count — Meta refuses an empty parameter as firmly as a newline
        // inside one, so the shape of the list has to match the day exactly.
        $parameters = [
            // Squished, not just split: `explode(' ', ...)` cuts on spaces and
            // leaves a newline or a tab in a name exactly where it was, and
            // `SendWhatsAppTemplate::sanitize()` throws on one — out through
            // this loop, taking every salesperson after this one with it.
            Str::squish(explode(' ', $seller->name)[0]),
            ...$named,
            ...($rest > 0 ? [$rest === 1 ? '1 item' : "{$rest} itens"] : []),
        ];

        $template = AssistantNotice::agendaTemplate($today->count());

        if ($this->option('dry-run')) {
            $this->line("  [{$seller->organization_id}] {$seller->name} <{$seller->whatsapp_number}> {$template}: ".implode(' | ', $parameters));

            return true;
        }

        return $notify->handle($seller, AssistantNotice::TodayAgenda, $parameters, template: $template) !== null;
    }

    /**
     * "Enviar a proposta revisada (Marcos Silva, atrasada)".
     *
     * The customer's name is in every line because the list is read on a phone
     * with no context around it — "ligar de volta" on its own is not something
     * anybody can act on before opening the app, which defeats the message.
     *
     * **A promise past its day says "(não veio)", not "(atrasada)".** Both are
     * the same fact about a date and opposite facts about who owes: a task is
     * the salesperson's debt, a promise is what the customer said they would do.
     * One word for both would read as a morning of things this person failed to
     * deliver, half of which are things that were promised *to* them — and the
     * whole value of separating the two lists ({@see AgendaEntryKind}) is lost
     * in the one place they are read side by side.
     */
    private function describe(AgendaEntry $entry): string
    {
        $suffix = match (true) {
            // Still listed, and with no verdict: nobody said this day, the scan
            // filled it in, and "(atrasada)" would accuse somebody of missing a
            // deadline nobody set.
            $entry->pastItsDay() && $entry->dueWasGuessed() => null,
            $entry->overdue() => $entry->kind === AgendaEntryKind::Promise ? 'não veio' : 'atrasada',
            (bool) $entry->time() => 'às '.$entry->time(),
            default => null,
        };

        // The title is what gets cut, never the suffix: "(atrasada)" and the
        // hour are the two words that decide whether somebody opens the app
        // now or after lunch, and they sit at the end where a naive truncation
        // of the whole line would take them first.
        $about = implode(', ', array_filter([Str::limit($entry->customer->name, self::NAME_CHARS), $suffix]));

        return Str::limit($entry->title, self::TITLE_CHARS)." ({$about})";
    }
}
