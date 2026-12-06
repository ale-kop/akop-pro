<?php

namespace App\Services;

use App\Enums\AgendaEntryKind;
use App\Enums\DealStatus;
use App\Enums\HighlightKind;
use App\Models\AgendaEntry;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\DealStage;
use App\Models\User;
use App\Models\WhatsappNumber;
use App\Support\Assistant\Horizon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Assembles "Visão geral" — everything on it is a real, user-scoped query, no
 * placeholder numbers. There is no deal value/probability anywhere in the
 * schema (see `Context`), so this deliberately never shows a currency figure;
 * counts and staleness are what the data actually supports.
 */
class DashboardOverviewService
{
    /**
     * How many agenda entries a caller gets back. Five is what fits on the
     * dashboard card and what fits in a WhatsApp bubble before it stops being
     * glanceable; `count` is what says the rest exist.
     */
    private const AGENDA_SHOWN = 5;

    /** How many highlights the home shows — two rows of three on a wide screen. */
    private const HIGHLIGHTS_SHOWN = 6;

    /**
     * How long since the last logged contact before a customer counts as
     * needing follow-up. Same order of magnitude as `CheckWhatsAppTokens`'s
     * own silence window, not tied to it.
     */
    public const STALE_AFTER_DAYS = 7;

    /**
     * `CheckWhatsAppTokens --silent-days`'s default — the connection health
     * badge here reads the same signal the scheduled command warns about,
     * just for one number instead of every organization.
     */
    public const SILENT_AFTER_DAYS = 10;

    /**
     * @return array{
     *     stageBuckets: Collection,
     *     recentActivity: Collection,
     *     weeklyAgenda: array{count: int, items: Collection},
     *     owedToMe: array{count: int, items: Collection},
     *     highlights: Collection,
     * }
     */
    public function forUser(User $user): array
    {
        return [
            'stageBuckets' => $this->stageBuckets($user),
            'recentActivity' => $this->recentActivity($user),
            'weeklyAgenda' => $this->weeklyAgenda($user),
            'owedToMe' => $this->owedToMe($user),
            'highlights' => $this->highlights($user),
        ];
    }

    /**
     * "Destaques das conversas": what stood out lately across this
     * salesperson's customers — the newest current one per customer and kind,
     * newest first, at most six.
     *
     * One per customer and kind because a customer who pushed back on the
     * price three times this week is one fact about that customer, not three
     * rows crowding out everybody else. Only their own customers, never a
     * colleague thread (`customers()` carries that scope).
     *
     * @return Collection<int, ConversationHighlight>
     */
    public function highlights(User $user): Collection
    {
        return ConversationHighlight::query()
            // Not a customer already written off: their objections are the
            // reason they were, and the home is about who can still be won.
            ->whereIn('customer_id', $user->customers()->whereNot(fn ($customer) => $customer->writtenOff())->select('id'))
            ->current()
            // A list of what is new. A standing fact never goes stale, so it
            // would sit here for good, ahead of this week's objections.
            ->whereNotIn('kind', HighlightKind::standingFacts())
            ->with(['interaction:id,occurred_at', 'customer:id,name'])
            ->latest('id')
            ->limit(60)
            ->get()
            ->sortByDesc(fn (ConversationHighlight $highlight) => $highlight->interaction?->occurred_at)
            ->unique(fn (ConversationHighlight $highlight) => $highlight->customer_id.':'.$highlight->kind->value)
            ->take(self::HIGHLIGHTS_SHOWN)
            ->values();
    }

    /**
     * "Me devem": what this salesperson's customers said they would do and
     * have not — every open promise, the overdue ones first and the undated
     * ones last.
     *
     * The other half of the agenda, kept as its own list because "o que eu
     * devo" and "o que me devem" are two questions ({@see AgendaEntryKind}).
     * Only their own customers and never a colleague thread: `customers()`
     * carries the thread scope.
     *
     * @return array{count: int, items: Collection<int, AgendaEntry>}
     */
    public function owedToMe(User $user): array
    {
        $promises = AgendaEntry::query()
            ->whereIn('customer_id', $user->customers()->select('id'))
            ->notADuplicate()
            ->where('kind', AgendaEntryKind::Promise)
            ->where('done', false)
            ->with('customer:id,name')
            ->orderByRaw('due_date is null')
            ->orderBy('due_date')
            ->orderBy('id');

        return [
            'count' => (clone $promises)->count(),
            'items' => $promises->limit(self::AGENDA_SHOWN)->get(),
        ];
    }

    /**
     * The board: one column per open step, holding this salesperson's deals.
     *
     * It used to be built from `customers.stage`, which no screen could set and
     * which every row therefore carried as `lead` — three columns where two
     * were always empty. The steps are the organization's own now, so the
     * columns are whatever they configured, in their order.
     *
     * **Only open steps.** "Sucesso" and "Não concretizado" are outcomes, not a
     * work queue, and the same argument the old docblock made for leaving
     * Churned off the board applies unchanged: a board is what is still moving.
     *
     * @return Collection<int, array{stage: DealStage, count: int, deals: Collection}>
     */
    private function stageBuckets(User $user): Collection
    {
        return DealStage::query()
            ->where('status', DealStatus::Open)
            ->ordered()
            ->get()
            ->map(fn (DealStage $stage) => [
                'stage' => $stage,
                // `deals()` builds a fresh query each call — no clone needed to
                // keep the count independent from the list below.
                'count' => $user->deals()->where('stage_id', $stage->id)->count(),
                'deals' => $user->deals()
                    ->where('stage_id', $stage->id)
                    ->with('customer:id,name')
                    ->orderByDesc('stage_entered_at')
                    ->limit(5)
                    ->get(['id', 'customer_id', 'title', 'value_cents', 'value_source', 'stage_entered_at']),
            ]);
    }

    /**
     * Customers this salesperson has not touched in a week.
     *
     * Public because it has two readers: the "quem está parado?" command and the
     * 08:00 WhatsApp digest. The staleness rule
     * is a product decision — which stages count, how never-contacted sorts —
     * and it is worth exactly one implementation. The digest reads
     * `customers` already ordered most-urgent-first and takes the head.
     *
     * @return array{count: int, customers: Collection}
     */
    public function needsFollowUp(User $user): array
    {
        $cutoff = now()->subDays(self::STALE_AFTER_DAYS);

        // Written off, and derived rather than declared — the `whereNotIn` that
        // once stood here filtered `inactive` and `churned` off a column no
        // screen could set, so it excluded nobody. `writtenOff()` is assembled
        // out of two things somebody actually did: they lost the negotiation,
        // and they have not written since. It only began meaning anything once
        // the assistant started asking whether a deal had closed.
        $stale = $user->customers()
            ->whereNot(fn ($customer) => $customer->writtenOff())
            ->with('latestInteraction')
            ->get(['id', 'name'])
            ->filter(fn (Customer $customer) => ! $customer->latestInteraction
                || $customer->latestInteraction->occurred_at->lt($cutoff))
            // Never contacted sorts first — that is at least as urgent as any
            // stale date, and Carbon has no "earliest possible" constant to
            // reach for instead.
            ->sortBy(fn (Customer $customer) => $customer->latestInteraction?->occurred_at ?? Carbon::createFromTimestamp(0));

        return [
            'count' => $stale->count(),
            'customers' => $stale->take(5)->values(),
        ];
    }

    private function recentActivity(User $user): Collection
    {
        return $user->interactions()
            ->with('customer:id,name')
            ->latest('occurred_at')
            ->limit(5)
            ->get();
    }

    /**
     * Due by the end of this week — with no lower bound, so an entry that is
     * already overdue (carried over from a previous week) still surfaces
     * here, sorted first by the same ascending order. An entry with no due date
     * has nothing to expire, so it never appears. Done tasks are not
     * filtered out: a completed task due this week still belongs on it, the
     * view just renders it struck through instead of dropping it — the point
     * is showing what the week looked like, not just what is still open.
     *
     * Both kinds are here. An event is as much a claim on Thursday as a task
     * is, and a "week" that showed only the things you tick off would leave the
     * meeting you are late for off the list.
     *
     * Public for the same reason as `needsFollowUp()`: the "minha agenda"
     * command answers from here, so the phone and the dashboard cannot drift on
     * what "esta semana" means.
     *
     * @return array{count: int, items: Collection}
     */
    /**
     * What the dashboard shows: everything due by the end of this week.
     *
     * Kept as its own name because that is the question the screen asks, and
     * delegated because the assistant asks a narrower version of it — one
     * window rule, or two that drift until Sunday's task shows up on one and
     * not the other.
     */
    public function weeklyAgenda(User $user): array
    {
        return $this->agendaWithin($user, Horizon::read(null));
    }

    /**
     * The same agenda over whichever window was asked for.
     *
     * The window rules live on the model, not here: an unfinished task carries
     * over past its day and an event does not, which is a fact about what those
     * two things *are* rather than about who is asking.
     *
     * @return array{count: int, items: Collection<int, AgendaEntry>}
     */
    public function agendaWithin(User $user, Horizon $horizon): array
    {
        $entries = AgendaEntry::whereHas('customer', fn ($query) => $query->where('assigned_to', $user->id))
            ->notADuplicate()
            ->when(
                $horizon->isWeek,
                fn ($query) => $query->inTheWeekOf($horizon->day),
                fn ($query) => $query->onTheDayOf($horizon->day),
            )
            ->with('customer:id,name')
            ->inAgendaOrder();

        return [
            // Counted before the limit, because the reply says how many were
            // left out and a count of what fitted would always say none.
            'count' => (clone $entries)->count(),
            'items' => $entries->limit(self::AGENDA_SHOWN)->get(),
        ];
    }

    /**
     * What today actually asks of this salesperson.
     *
     * The two kinds have different lower bounds and that is the whole rule,
     * stated on {@see AgendaEntry::scopeOnTheDayOf()}: an
     * unfinished task carries over, because that is what a deadline is, while
     * yesterday's meeting is over whether or not anybody went. A list that put
     * last week's meetings on today would be wrong every Monday.
     *
     * No `limit` here, unlike the week above: this is read out over WhatsApp by
     * `assistant:daily-digest`, which does its own truncating and has to know
     * how many it left out.
     *
     * @return Collection<int, AgendaEntry>
     */
    public function todayAgenda(User $user): Collection
    {
        return AgendaEntry::whereHas('customer', fn ($query) => $query->where('assigned_to', $user->id))
            ->notADuplicate()
            ->onTheDayOf(now())
            ->with('customer:id,name')
            ->inAgendaOrder()
            ->get();
    }

    /**
     * One number per salesperson is the Coexistence norm (see
     * `WhatsappNumber`'s own docblock) — reading the first one is reading
     * "the" connection, not an arbitrary pick among several.
     *
     * Public because the setup card on the home and the evidence screen's
     * connect card ask the same question — whether this
     * person's line is connected and healthy — and a second reading of it would
     * offer "Conectar" on a line the dashboard calls connected.
     *
     * @return array{connected: bool, issue: ?string, number: ?WhatsappNumber}
     */
    public function whatsappHealth(User $user): array
    {
        $number = $user->whatsappNumbers()->with('account')->first();

        if (! $number) {
            return ['connected' => false, 'issue' => 'not_connected', 'number' => null];
        }

        if ($number->account?->tokenExpired()) {
            return ['connected' => false, 'issue' => 'token_expired', 'number' => $number];
        }

        if ($number->last_event_at && $number->last_event_at->lt(now()->subDays(self::SILENT_AFTER_DAYS))) {
            return ['connected' => false, 'issue' => 'silent', 'number' => $number];
        }

        return ['connected' => true, 'issue' => null, 'number' => $number];
    }
}
