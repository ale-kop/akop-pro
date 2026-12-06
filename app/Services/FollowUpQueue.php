<?php

namespace App\Services;

use App\Actions\FollowUp\RecordWait;
use App\Enums\AgendaEntryKind;
use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use App\Enums\HighlightKind;
use App\Enums\RecommendationVerdict;
use App\Models\AgendaEntry;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\FollowUpAnswer;
use App\Models\Interaction;
use App\Models\User;
use App\Services\Customers\RecommendationService;
use App\Support\Customers\Recommendation;
use App\Support\FollowUp\Question;
use App\Support\FollowUp\Reason;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "Para decidir hoje" — the questions the home asks a salesperson, one card at
 * a time.
 *
 * **Everything here is read, nothing is generated.** Four things on record go
 * cold on their own ({@see FollowUpSignal}): a task's day passes, a promise's
 * day passes, a deal outstays its step, a negotiation goes a week without a
 * word. Each is a `SELECT`, so the queue costs nothing to draw and is right on
 * every load. The one generated part, the message to send, is the
 * recommendation's — read from its cache and never computed here, for the
 * reason {@see \App\View\Components\Customers\Recommendation} gives: the home is
 * opened all day long, and a page that spent a model call per visit would be a
 * tax on looking at it.
 *
 * **One card per customer.** Three cold things about Marcos are one
 * conversation with Marcos, so the reasons are folded together and the most
 * urgent one decides what is asked.
 *
 * **An answer quiets what it answered** ({@see FollowUpAction::quietUntil()}),
 * for whoever gave it: the reasons that were on the card, by key, and nothing
 * that goes cold afterwards. Without it, "lembrar em 7 dias" would be followed
 * on the next load by the same question, since nothing on record changed.
 *
 * **"Esperar" is an answer too.** A reading that says to wait, or that the move
 * is the customer's, is recorded as one ({@see RecordWait}) by whichever button
 * paid for it, and the customer is named under the queue instead — the home
 * looked, and the right thing is to leave them alone. A cached wait with no
 * such answer (read before it existed) does the same for as long as it lasts.
 */
class FollowUpQueue
{
    /** How many cards the pile holds. The rest wait their turn. */
    public const SHOWN = 6;

    /**
     * How far back a task or a promise past its day still asks. The scan
     * writes tasks nobody ticks off, and without a horizon the oldest of them
     * would open every morning. "Me devem" and the week's agenda still list
     * them; the queue is for what can still be saved.
     */
    public const OVERDUE_HORIZON_DAYS = 30;

    public function __construct(
        private readonly RecommendationService $recommendations,
    ) {}

    /**
     * @return array{questions: Collection<int, Question>, more: int, notNow: Collection<int, array{customer: Customer, until: ?string}>}
     */
    public function for(User $user): array
    {
        $quiet = FollowUpAnswer::query()
            ->quieting()
            ->where('user_id', $user->getKey())
            ->get(['id', 'customer_id', 'reasons', 'action', 'quiet_until']);

        // Rows from before `reasons` existed quiet the whole customer, as they
        // did when they were written.
        $quietKeys = $quiet->pluck('reasons')->filter()->flatten()->flip();

        $reasons = $this->reasons($user, $quiet->whereNull('reasons')->pluck('customer_id')->all())
            ->reject(fn (Reason $reason) => $quietKeys->has($reason->key()))
            ->groupBy(fn (Reason $reason) => $reason->subject->customer_id);

        $customers = Customer::query()
            ->whereIn('id', $reasons->keys())
            ->with(['latestInteraction', 'organization'])
            ->get()
            ->keyBy('id');

        $ranked = $reasons
            ->map(fn (Collection $each) => $each->sort(fn (Reason $a, Reason $b) => $a->outranks($b) ? -1 : 1)->values())
            ->filter(fn (Collection $each, int $customerId) => $customers->has($customerId))
            ->sort(fn (Collection $a, Collection $b) => $a->first()->outranks($b->first()) ? -1 : 1);

        // Who the readings said to leave alone, still under their "esperar".
        $waits = $quiet->where('action', FollowUpAction::Wait)->keyBy('customer_id');

        $notNow = Customer::query()
            ->whereIn('id', $waits->keys())
            ->where('assigned_to', $user->getKey())
            ->get()
            ->map(fn (Customer $customer) => [
                'customer' => $customer,
                'until' => 'pergunto de novo em '.$waits[$customer->getKey()]->quiet_until->format('d/m'),
            ]);

        // What stood out about each of them, so the card can say it beside why
        // they came up — one query for the whole pile, not one per card.
        $highlights = ConversationHighlight::query()
            ->whereIn('customer_id', $customers->keys())
            ->current()
            ->with('interaction:id,occurred_at')
            ->get()
            ->groupBy('customer_id');

        $questions = collect();
        $inspected = 0;

        foreach ($ranked as $customerId => $each) {
            // Bounded twice: by the cards the pile holds, and by how many
            // customers are looked at to fill it — each look is a handful of
            // indexed reads for the cache's fingerprint, and a seller with
            // thirty customers on "esperar" should not pay for thirty.
            if ($questions->count() === self::SHOWN || $inspected === self::SHOWN * 2) {
                break;
            }

            $inspected++;

            $customer = $customers[$customerId];
            $advice = $this->recommendations->cached($customer);

            if (in_array($advice?->verdict, [RecommendationVerdict::Wait, RecommendationVerdict::TheirMove], true)) {
                $notNow->push(['customer' => $customer, 'until' => $advice->until]);

                continue;
            }

            $questions->push($this->question($user, $customer, $each, $advice, $highlights->get($customerId, collect())));
        }

        return [
            'questions' => $questions,
            'more' => $ranked->count() - $inspected,
            'notNow' => $notNow->values(),
        ];
    }

    /**
     * Every cold thing about one customer for this salesperson, most urgent
     * first — **whatever any answer is quieting**.
     *
     * The one definition of "this question still holds", for whoever needs it
     * outside the pile: an answer is refused when its reason is not here
     * (somebody completed the task, a colleague won the deal), and a reading
     * that says "esperar" quiets what is here. A second, looser copy of these
     * rules is how "Não fechou" turned a won deal into a lost one.
     *
     * @return Collection<int, Reason>
     */
    public function reasonsFor(User $user, Customer $customer): Collection
    {
        return $this->reasons($user, [], $customer)
            ->sort(fn (Reason $a, Reason $b) => $a->outranks($b) ? -1 : 1)
            ->values();
    }

    /**
     * Every cold thing on record for this salesperson.
     *
     * Only their own customers, and never a colleague thread: `customers()`
     * carries the colleague-thread scope, and a thread is not somebody being
     * sold to (`CustomerPolicy::sell`). A customer already written off is left
     * alone — the same rule as "quem está parado?".
     *
     * @param  array<int, int>  $quietCustomers  left out whole
     * @return Collection<int, Reason>
     */
    private function reasons(User $user, array $quietCustomers, ?Customer $only = null): Collection
    {
        $eligible = $user->customers()
            ->whereNot(fn ($customer) => $customer->writtenOff())
            ->whereNotIn('id', $quietCustomers)
            ->when($only, fn ($query) => $query->whereKey($only->getKey()))
            ->select('id');

        return collect()
            ->concat($this->overdueEntries($eligible))
            ->concat($this->staleDeals($user, $eligible))
            ->concat($this->silentDeals($user, $eligible));
    }

    /**
     * Tasks and promises whose day has passed with nothing ticked — the same
     * rule as {@see AgendaEntry::overdue()}, as a query, within
     * {@see OVERDUE_HORIZON_DAYS}, so a date the scan filled in asks nobody
     * anything. Duplicates the scan flagged stay out, as they do on every
     * aggregate read-out.
     *
     * @return Collection<int, Reason>
     */
    private function overdueEntries($eligible): Collection
    {
        return AgendaEntry::query()
            ->whereIn('customer_id', $eligible)
            ->notADuplicate()
            ->whereIn('kind', AgendaEntryKind::completableCases())
            ->where('done', false)
            ->dayWasSaid()
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', today())
            ->whereDate('due_date', '>=', today()->subDays(self::OVERDUE_HORIZON_DAYS))
            ->with('interaction')
            ->get()
            ->map(function (AgendaEntry $entry) {
                $promise = $entry->kind === AgendaEntryKind::Promise;

                return new Reason(
                    signal: $promise ? FollowUpSignal::OverduePromise : FollowUpSignal::OverdueTask,
                    subject: $entry,
                    since: $entry->due_date,
                    coldSince: $entry->due_date->copy()->addDay()->startOfDay(),
                    line: ($promise ? 'Promessa' : 'Tarefa')." “{$entry->title}” venceu ".$this->ago($entry->due_date),
                );
            });
    }

    /**
     * @return Collection<int, Reason>
     */
    private function staleDeals(User $user, $eligible): Collection
    {
        return $user->deals()
            ->open()
            ->pastItsStage()
            ->whereIn('customer_id', $eligible)
            ->with('stage')
            ->get()
            ->map(fn (Deal $deal) => new Reason(
                signal: FollowUpSignal::StaleDeal,
                subject: $deal,
                since: $deal->stage_entered_at,
                coldSince: $deal->stage_entered_at->copy()->addDays($deal->stage->stale_after_days),
                line: $this->days($deal->stage_entered_at)." dias em {$deal->stage->name} (prazo da etapa: {$deal->stage->stale_after_days})",
            ));
    }

    /**
     * Open negotiations whose customer nobody has spoken to in a week — the
     * window "quem está parado?" uses ({@see DashboardOverviewService::needsFollowUp()}).
     *
     * Only a deal at least that old: one opened this morning has had no time to
     * go quiet, whatever its conversation looks like.
     *
     * @return Collection<int, Reason>
     */
    private function silentDeals(User $user, $eligible): Collection
    {
        $cutoff = now()->subDays(DashboardOverviewService::STALE_AFTER_DAYS);

        return $user->deals()
            ->open()
            ->whereIn('customer_id', $eligible)
            ->where('opened_at', '<', $cutoff)
            ->whereNotIn('customer_id', Interaction::query()
                ->onItsSellersLine()
                ->where('occurred_at', '>=', $cutoff)
                ->whereNotNull('customer_id')
                ->select('customer_id'))
            ->with(['stage', 'customer.latestInteraction'])
            ->get()
            ->map(function (Deal $deal) {
                $last = $deal->customer?->latestInteraction?->occurred_at;

                return new Reason(
                    signal: FollowUpSignal::SilentDeal,
                    subject: $deal,
                    since: $last ?? $deal->opened_at,
                    coldSince: ($last ?? $deal->opened_at)->copy()->addDays(DashboardOverviewService::STALE_AFTER_DAYS),
                    line: $last ? $this->days($last).' dias sem conversa' : 'Nenhuma conversa registrada',
                );
            });
    }

    /**
     * @param  Collection<int, Reason>  $reasons  the primary one first
     * @param  Collection<int, ConversationHighlight>  $highlights
     */
    private function question(User $user, Customer $customer, Collection $reasons, ?Recommendation $advice, Collection $highlights): Question
    {
        $reason = $reasons->first();
        $first = Str::before(Str::squish($customer->name), ' ');
        $subject = $reason->subject;
        $acts = $advice?->verdict->actionable() === true;

        $lines = $reasons->pluck('line')->unique()->values();

        // Who spoke last is a fact the record has and the seller often does
        // not: a silence after their own message is a different silence.
        $last = $customer->latestInteraction;
        if ($last?->outbound()) {
            $lines->push('A última mensagem da conversa foi sua');
        } elseif ($last?->inbound()) {
            $lines->push('A última mensagem da conversa foi do cliente');
        }

        [$eyebrow, $lead, $ask, $why] = match ($reason->signal) {
            FollowUpSignal::OverdueTask => [
                'Tarefa vencida'.($subject->source?->announced() ? ' · '.$subject->source->label() : ''),
                'Era para '.$subject->due_date->format('d/m').' e ainda não foi marcada como feita.',
                "Posso remarcar “{$subject->title}” para hoje?",
                'Assim ela entra no seu dia em vez de ficar para trás. Se já foi feita, me diga e eu concluo.',
            ],
            FollowUpSignal::OverduePromise => [
                'Promessa vencida',
                "{$first} ficou de fazer isso até ".$subject->due_date->format('d/m').' e não há sinal de que fez.',
                "Posso abrir a conversa para lembrar {$first}?",
                'Um lembrete curto costuma bastar — e mostra que você está acompanhando.',
            ],
            FollowUpSignal::StaleDeal => [
                "Esfriou · {$subject->stage->name}",
                $this->days($subject->stage_entered_at)." dias na etapa, quando o prazo é {$subject->stage->stale_after_days}.",
                "A negociação “{$subject->title}” ainda está de pé?",
                'Se está, vale falar antes que esfrie de vez. Se não, eu tiro do quadro e paro de perguntar.',
            ],
            FollowUpSignal::SilentDeal => [
                "Sem conversa · {$subject->stage->name}",
                'Uma negociação aberta e '.($customer->latestInteraction ? $this->days($customer->latestInteraction->occurred_at).' dias' : 'nenhuma conversa').' sem falar com o cliente.',
                "Posso abrir a conversa com {$first}?",
                'Uma mensagem agora mantém a negociação viva.',
            ],
        };

        return new Question(
            customer: $customer,
            reason: $reason,
            lines: $lines->all(),
            eyebrow: $eyebrow,
            title: $customer->name.' — '.$subject->title,
            lead: $lead,
            ask: $ask,
            // The reading's own reason, when it has one that asks for
            // something: it names what in the record led there, which a
            // sentence worded from the signal cannot.
            why: $acts && filled($advice->because) ? $advice->because : $why,
            choices: $reason->signal->choices(),
            quote: $this->quote($user, $customer, $reason),
            advice: $advice,
            // The newest of each kind, in the order the labels are read.
            highlights: $highlights
                ->sortByDesc(fn (ConversationHighlight $highlight) => $highlight->interaction?->occurred_at)
                ->unique(fn (ConversationHighlight $highlight) => $highlight->kind->value)
                ->sortBy(fn (ConversationHighlight $highlight) => array_search($highlight->kind, HighlightKind::cases(), true))
                ->values()
                ->all(),
        );
    }

    /**
     * "O que o cliente disse": the message an entry was read out of, or the
     * customer's last message — shown only when the viewer may read its words
     * (AGENTS.md, "A WhatsApp message's words are its line owner's").
     */
    private function quote(User $user, Customer $customer, Reason $reason): ?Interaction
    {
        $message = $reason->subject instanceof AgendaEntry && $reason->subject->interaction?->inbound()
            ? $reason->subject->interaction
            : $customer->interactions()
                ->onTheSellersLine($customer)
                ->where('metadata->direction', 'in')
                ->latest('occurred_at')
                ->first();

        return $message && filled($message->content) && $message->textVisibleTo($user) ? $message : null;
    }

    private function days(Carbon $since): int
    {
        return (int) $since->copy()->startOfDay()->diffInDays(today());
    }

    /**
     * "ontem" · "há 5 dias (30/10)".
     */
    private function ago(Carbon $day): string
    {
        $days = $this->days($day);

        return $days === 1 ? 'ontem' : "há {$days} dias (".$day->format('d/m').')';
    }
}
