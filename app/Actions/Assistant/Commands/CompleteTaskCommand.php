<?php

namespace App\Actions\Assistant\Commands;

use App\Actions\Agenda\CompleteAgendaEntry;
use App\Enums\AgendaEntryKind;
use App\Jobs\HandleAssistantCommand;
use App\Models\AgendaEntry;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\User;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Written;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "concluir" — the other half of a list that can be written to.
 *
 * Everything else on this channel can *open* a commitment: the scan writes what
 * a customer asked for, the salesperson dictates a task, the recommendation
 * offers one. Nothing could close one. `AgendaEntryController::toggle()` was the
 * only writer of `agenda_entries.done` in the whole application, so somebody
 * working out of WhatsApp could create by voice and then had to open the app to
 * tick it off — and a list that keeps items already done is a list people stop
 * reading, which is the failure the morning digest exists to avoid.
 *
 * **The write is never a guess.** Two shapes reach it and neither interprets
 * anything:
 *
 * - a bare "concluir" lists what is open, numbered, and waits — the number is
 *   answered by `HandleAssistantCommand::answeredPendingCompletion()`, which is
 *   a digit matched against a list this reply printed;
 * - "concluir a proposta do Marcos" filters that same list by the words in the
 *   message, and closes the entry **only when exactly one survives**. The filter
 *   is a token match against the title and the customer's name, in PHP — not
 *   `ResolveCustomer`, whose last rung matches at 72% similarity and would
 *   happily close the wrong person's task.
 *
 * That is why this is an ordinary read command that happens to change something
 * ({@see ChangesARecord}) rather than a {@see WriteCommand}. A write command
 * turns free text into a *new* record and therefore drafts, states the draft
 * back and waits for a yes. Here there is nothing to state back: the entry
 * already exists, the salesperson has already been shown it, and `desfazer` puts
 * it straight back on the list.
 */
class CompleteTaskCommand implements AssistantCommand, ChangesARecord, OffersAChoice
{
    /**
     * How many options are numbered before the reply says how many were left
     * out.
     *
     * Nine, so the answer is always one digit — this is read standing up, and a
     * list longer than that stops being scannable on a phone anyway. The
     * remainder line is what keeps a busy list from looking like a short one.
     */
    public const SHOWN = 9;

    /**
     * A ceiling on the rows read before the filter runs.
     *
     * The filter is a token match and therefore in PHP, so this is the one place
     * a salesperson with a very long backlog could turn one message into a large
     * query. Far above anything a real list reaches, and here so that "far
     * above" is a number rather than an assumption.
     */
    private const READ = 200;

    /**
     * How long the numbered list stays answerable.
     *
     * The same ten minutes `HandleAssistantCommand` gives its own numbered
     * lists, and for the same reason rather than by coincidence: "responda 1"
     * ten minutes later means something else entirely, and a stale offer would
     * tick off whatever happens to sit at that position now.
     */
    private const TTL_MINUTES = 10;

    /**
     * Words dropped before the filter runs.
     *
     * Connectors and the command's own vocabulary — a salesperson writing
     * "concluir a tarefa do Marcos" means the Marcos one, and matching on the
     * literal word "tarefa" would exclude every title that does not contain it,
     * which is all of them. Anything of two characters or fewer is dropped by
     * length, so the short connectors are not repeated here.
     */
    private const NOISE = [
        'dos', 'das', 'com', 'para', 'pra', 'pro', 'meu', 'minha', 'essa',
        'esse', 'isso', 'aquela', 'aquele', 'tarefa', 'tarefas', 'promessa',
        'concluir', 'concluida', 'concluido', 'conclui', 'fechar', 'fecha',
        'finalizar', 'finaliza', 'marcar', 'como', 'feita', 'feito', 'pronto',
        'que', 'uma', 'seu', 'sua',
    ];

    private ?array $offer = null;

    private ?Written $wrote = null;

    public function __construct(
        private readonly CompleteAgendaEntry $completer,
    ) {}

    public function offered(): ?array
    {
        return $this->offer;
    }

    public function wrote(): ?Written
    {
        return $this->wrote;
    }

    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $open = $this->open($seller);

        if ($open->isEmpty()) {
            return 'Você não tem nada em aberto pra concluir. 👏';
        }

        $terms = $this->terms($words);
        $matched = $this->matching($open, $terms);

        // The words named nothing on the list. Said out loud rather than
        // answered with the whole list silently — somebody who typed a title is
        // about to pick a number believing the filter worked.
        if ($terms !== [] && $matched->isEmpty()) {
            return $this->ask($seller, $open, 'Não achei nada com isso. Do que está em aberto:');
        }

        // Exactly one thing matches words the salesperson chose themselves.
        // Committed straight away for the same reason a write typed in the
        // grammar is: nothing interpreted this, and `desfazer` is the net.
        if ($terms !== [] && $matched->count() === 1) {
            return $this->complete($seller, $matched->first());
        }

        return $this->ask($seller, $matched, 'O que você quer marcar como concluído?');
    }

    /**
     * Ticks one off and remembers it, so the reply can carry it to `desfazer`.
     *
     * Public because the numbered answer lands in
     * {@see HandleAssistantCommand::answeredPendingCompletion()} rather than
     * here, and both paths have to produce the same sentence and the same
     * record.
     */
    public function complete(User $seller, AgendaEntry $entry): string
    {
        $this->wrote = $this->completer->handle($seller, $entry);

        // Gone, already done, or not this salesperson's to touch. Reported as a
        // fact rather than as a failure: all three are things that may simply
        // have happened on the screen since the list was drawn.
        return $this->wrote?->text ?? 'Essa já não está em aberto.';
    }

    /**
     * Everything this salesperson could tick off right now.
     *
     * **Not a window, deliberately.** The agenda is a question about days and is
     * bounded by one; this is the question "what can I close", and a deadline is
     * not what decides that — a task with no date at all is the commonest thing
     * somebody dictates ("tarefa do João: ligar"), and one due next month is
     * still something they may have just done. `inAgendaOrder()` puts the
     * overdue and the soonest first, which is the part that matters, and
     * PostgreSQL sorts the undated ones last on its own.
     *
     * @return Collection<int, AgendaEntry>
     */
    private function open(User $seller): Collection
    {
        return AgendaEntry::whereHas('customer', fn ($query) => $query->where('assigned_to', $seller->id))
            // An event is not something anybody concludes — it happens, and then
            // it has happened. The database says the same thing through
            // `agenda_entries_events_are_never_done`, so offering one here would
            // be offering an action that cannot be performed.
            ->whereIn('kind', AgendaEntryKind::completableCases())
            ->where('done', false)
            // `organization_id`, `kind` and `assigned_to` are not decoration in
            // this column list: `CustomerPolicy::update()` reads them (a
            // colleague thread is its owner's alone), and `complete()` puts a
            // customer from here straight through that policy. Left out, the
            // list renders perfectly and the completion throws
            // `MissingAttributeException` on a queue — a column-constrained
            // eager load meeting a policy, which is invisible until the one path
            // that authorizes runs.
            ->with('customer:id,name,organization_id,kind,assigned_to')
            ->inAgendaOrder()
            ->limit(self::READ)
            ->get();
    }

    /**
     * @param  Collection<int, AgendaEntry>  $open
     * @param  array<int, string>  $terms
     * @return Collection<int, AgendaEntry>
     */
    private function matching(Collection $open, array $terms): Collection
    {
        if ($terms === []) {
            return $open;
        }

        return $open->filter(function (AgendaEntry $entry) use ($terms) {
            $haystack = Str::of($entry->title.' '.($entry->customer?->name ?? ''))
                ->ascii()
                ->lower()
                ->value();

            foreach ($terms as $term) {
                if (! str_contains($haystack, $term)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * The words worth matching on, flattened the way the haystack is.
     *
     * Every term has to appear, which is what makes "a proposta do Marcos" pick
     * the Marcos proposal out of three proposals. An OR would match all three
     * and an exact-phrase match would match none — the title is
     * "Enviar a proposta revisada", and nobody types a title back verbatim.
     *
     * @return array<int, string>
     */
    private function terms(?string $words): array
    {
        $normalized = Str::of((string) $words)->ascii()->lower()->squish()->value();

        return collect(preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->map(fn (string $word) => trim($word, " \t\n\r\0\x0B?!.,;:()[]\"'"))
            ->filter(fn (string $word) => mb_strlen($word) > 2 && ! in_array($word, self::NOISE, true))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Draws the numbered list and leaves it open for a digit.
     *
     * @param  Collection<int, AgendaEntry>  $entries
     */
    private function ask(User $seller, Collection $entries, string $heading): string
    {
        $shown = $entries->take(self::SHOWN)->values();

        $this->offer = [
            'kind' => AssistantMessage::OFFER_COMPLETION,
            // Ids and not titles: the number is read back minutes later, and the
            // row is re-read inside the tenant then rather than trusted from
            // what was printed.
            'entries' => $shown->pluck('id')->all(),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->toDateTimeString(),
        ];

        $left = $entries->count() - $shown->count();

        return Reply::compose([
            "*{$heading}*",
            '',
            $shown->map(fn (AgendaEntry $entry, int $index) => sprintf(
                '%d. %s — %s (%s)',
                $index + 1,
                $entry->title,
                $entry->customer?->name ?? 'sem cliente',
                $this->when($entry),
            ))->implode("\n"),
            '',
            $left > 0 ? "_…e mais {$left}. Dá pra filtrar: *concluir proposta*._" : null,
            'Responda só o número.',
        ]);
    }

    /**
     * "venceu 05/09" · "até 12/09" · "sem prazo".
     *
     * Neutral about who is late on purpose. The same list holds tasks the
     * salesperson owes and promises the customer made, and "atrasada" printed on
     * a promise reads as one more thing this person failed to deliver — the
     * distinction the two kinds exist to keep. A date says the same thing and
     * takes no side.
     */
    private function when(AgendaEntry $entry): string
    {
        // A day the scan filled in is no deadline, so it reads as having none.
        if (! $entry->due_date || $entry->dueWasGuessed()) {
            return 'sem prazo';
        }

        return ($entry->overdue() ? 'venceu ' : 'até ').$entry->whenLabel();
    }
}
