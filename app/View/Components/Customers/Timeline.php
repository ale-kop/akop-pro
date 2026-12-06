<?php

namespace App\View\Components\Customers;

use App\Actions\LinkedDevice\MarkChatPersonal;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Search\Unaccented;
use App\View\Components\Concerns\Renderable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * A customer's history, reading real `Interaction` rows.
 *
 * Outgoing messages show the delivery receipt — the signal the webhook records
 * in `metadata->wa_status`. Without it, a message refused by Meta sits in the
 * timeline looking exactly like a delivered one.
 *
 * It shows a page of the history at a time, newest first, and can be narrowed
 * by words and by a period. The filters come from the request itself, like
 * `CustomerList`'s: the project's filter pattern re-sends the address over
 * AJAX, so the slot comes back already filtered. "Ver mais" is a filter too —
 * `filter[shown]` — so a page reloaded keeps what was open.
 *
 * ## "Ver no histórico"
 *
 * A highlight and a recommendation point at the message they came from, and
 * that message can be many pages down. Opening the whole history to reach it
 * would load what nobody asked for; an anchor to a row that is not on the page
 * does nothing, with no sign that it did not work. So the link names the
 * message (`filter[around]`) and, when it is not among the newest page, the
 * list becomes a *window around it*: a few newer rows above, the message
 * marked, a few older below, and a button at each end to open more. Search and
 * period are ignored while a message is named, since the message need not match
 * them, and a new search leaves the window (`reset`).
 */
class Timeline extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-timeline-slot';

    /** How many rows a page holds, and how many "Ver mais" adds. */
    public const PAGE = 20;

    /** A ceiling on `filter[shown]`, which is typed in an address bar as easily as clicked. */
    public const MAX_SHOWN = 1000;

    /** What the window around a named message opens with: rows newer than it, and rows older. */
    public const CONTEXT_AFTER = 4;

    public const CONTEXT_BEFORE = 8;

    public Collection $interactions;

    /** Whether there is history past what is shown, under the same filters. */
    public bool $hasMore;

    /** Whether the list is a window around a named message, and then whether newer rows lie above it. */
    public bool $inContext = false;

    public bool $hasNewer = false;

    /** The named message, when it is on the page: the row to mark. */
    public ?int $focusId = null;

    /** When the named message was sent, for the line that says what the window is around. */
    public ?Carbon $focusedAt = null;

    /** Whether the viewer's own the direct connection wrote rows here, which they may call personal. */
    public bool $personalOffered;

    /**
     * Whose eyes the rows are drawn for. Each row's text is decided against it
     * (`Interaction::textVisibleTo()`) while rendering, never by what was
     * queried — every AJAX caller renders this component too.
     */
    public ?User $viewer;

    /** @var array{search: string, from: string, to: string, shown: int, around: int, after: int, before: int} */
    public array $filters;

    public function __construct(public Customer $customer)
    {
        $this->viewer = $viewer = auth()->user();
        $this->filters = static::requestedFilters();

        $target = $this->filters['around'] ? static::target($customer, $viewer, $this->filters['around']) : null;

        if ($target) {
            // The message need not match a search typed before the link was
            // followed, so what it names wins over what narrowed the list.
            $this->filters = [...$this->filters, 'search' => '', 'from' => '', 'to' => ''];
        }

        if ($target && static::newerThan($customer, $viewer, $target)->count() >= $this->filters['shown']) {
            $this->inContext = true;
            [$this->interactions, $this->hasNewer, $this->hasMore] = static::window($customer, $viewer, $target, $this->filters);
            $this->focusId = $target->getKey();
            $this->focusedAt = $target->occurred_at;
        } else {
            $rows = static::query($customer, $viewer, $this->filters);
            $this->hasMore = $rows->count() > $this->filters['shown'];
            $this->interactions = $rows->take($this->filters['shown']);
            $this->focusId = $target && $this->interactions->contains('id', $target->getKey()) ? $target->getKey() : null;
        }

        $this->personalOffered = $viewer !== null
            && app(MarkChatPersonal::class)->hasRows($customer, WhatsappLinkedDevice::where('user_id', $viewer->id)->pluck('id')->all());
    }

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    /**
     * What the request asks for, read leniently: a filter is a convenience, so
     * a period that does not parse is ignored rather than answered with an
     * error page.
     *
     * @return array{search: string, from: string, to: string, shown: int, around: int, after: int, before: int}
     */
    public static function requestedFilters(): array
    {
        $input = request()->input('filter', []);
        $input = is_array($input) ? $input : [];

        $text = fn (string $key) => is_string($input[$key] ?? null) ? trim($input[$key]) : '';

        return [
            'search' => mb_substr($text('search'), 0, 200),
            'from' => static::moment($text('from')) ? $text('from') : '',
            'to' => static::moment($text('to')) ? $text('to') : '',
            'shown' => max(static::PAGE, min(static::MAX_SHOWN, (int) ($input['shown'] ?? 0))),
            'around' => max(0, (int) ($input['around'] ?? 0)),
            'after' => max(static::CONTEXT_AFTER, min(static::MAX_SHOWN, (int) ($input['after'] ?? 0))),
            'before' => max(static::CONTEXT_BEFORE, min(static::MAX_SHOWN, (int) ($input['before'] ?? 0))),
        ];
    }

    /**
     * Where a "ver no histórico" link goes: the customer's address, asking for
     * the window around that message, and the anchor for when it is already
     * drawn. In the panel `history-link.js` scrolls to it, or asks this same
     * address as JSON for the timeline around it; anywhere else it is followed.
     */
    public static function historyUrl(Customer $customer, int $interactionId): string
    {
        return route('customers.show', [$customer, 'filter' => ['around' => $interactionId]]).'#interaction-'.$interactionId;
    }

    /** The named message, if it is this customer's, still there, and the viewer's to read. */
    private static function target(Customer $customer, ?User $viewer, int $id): ?Interaction
    {
        return Interaction::where('customer_id', $customer->getKey())->whereTextVisibleTo($viewer)->find($id);
    }

    /**
     * The customer's messages newer than this one, in the order the list is
     * drawn in: `occurred_at`, then `id`. Compared on the raw stored value so a
     * fraction of a second is not rounded away by the Carbon it would become.
     */
    private static function newerThan(Customer $customer, ?User $viewer, Interaction $target): Builder
    {
        $at = $target->getRawOriginal('occurred_at');

        return Interaction::where('customer_id', $customer->getKey())
            ->whereTextVisibleTo($viewer)
            ->where(fn (Builder $query) => $query
                ->where('occurred_at', '>', $at)
                ->orWhere(fn (Builder $tie) => $tie->where('occurred_at', $at)->where('id', '>', $target->getKey())));
    }

    private static function olderThan(Customer $customer, ?User $viewer, Interaction $target): Builder
    {
        $at = $target->getRawOriginal('occurred_at');

        return Interaction::where('customer_id', $customer->getKey())
            ->whereTextVisibleTo($viewer)
            ->where(fn (Builder $query) => $query
                ->where('occurred_at', '<', $at)
                ->orWhere(fn (Builder $tie) => $tie->where('occurred_at', $at)->where('id', '<', $target->getKey())));
    }

    /**
     * Rows newer than the message, the message, rows older — newest first, like
     * the list. One row more than asked on each side says whether there is more
     * there without counting the history.
     *
     * @param  array{after: int, before: int}  $filters
     * @return array{0: Collection, 1: bool, 2: bool} the rows, whether newer ones lie above, whether older ones lie below
     */
    private static function window(Customer $customer, ?User $viewer, Interaction $target, array $filters): array
    {
        $newer = static::newerThan($customer, $viewer, $target)->with('user:id,name', 'media')
            ->orderBy('occurred_at')->orderBy('id')->limit($filters['after'] + 1)->get();

        $older = static::olderThan($customer, $viewer, $target)->with('user:id,name', 'media')
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit($filters['before'] + 1)->get();

        $target->load('user:id,name', 'media');

        return [
            $newer->take($filters['after'])->reverse()->values()->push($target)->concat($older->take($filters['before']))->values(),
            $newer->count() > $filters['after'],
            $older->count() > $filters['before'],
        ];
    }

    /**
     * One row more than is shown, which is how "Ver mais" knows to appear
     * without counting the whole history.
     *
     * The author appears on every row, so the relation comes along: without it
     * this is an N+1 that only shows up on a customer with a long history —
     * precisely the ones whose screen gets opened most.
     *
     * @param  array{search: string, from: string, to: string, shown: int}  $filters
     */
    public static function query(Customer $customer, ?User $viewer, array $filters): Collection
    {
        $from = static::moment($filters['from']);
        $to = static::moment($filters['to']);

        return Interaction::where('customer_id', $customer->getKey())
            // Only the rows the viewer may read (owner's decision, 2026-11-10):
            // a message on another seller's line is that seller's conversation,
            // and listed with its words withheld it still said that it exists,
            // when, and how often.
            ->whereTextVisibleTo($viewer)
            // Accents folded on both sides, as in every search box here.
            ->when($filters['search'] !== '', fn ($query) => $query
                ->where(fn ($query) => Unaccented::contains($query, 'content', $filters['search'])))
            ->when($from, fn ($query) => $query->where('occurred_at', '>=', $from))
            // The field picks a minute, and the whole of it is meant.
            ->when($to, fn ($query) => $query->where('occurred_at', '<=', $to->endOfMinute()))
            ->with('user:id,name')
            // Same reason as `user`, one row further: every message with a file
            // renders its name and size, and without this a customer who sends
            // photos turns the timeline into one query per attachment.
            ->with('media')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($filters['shown'] + 1)
            ->get();
    }

    /** Whether anything narrows the history — what the empty state has to tell apart. */
    private function filtering(): bool
    {
        return $this->filters['search'] !== '' || $this->filters['from'] !== '' || $this->filters['to'] !== '';
    }

    /**
     * The kinds the form offers — `Call` first, because the reason this form
     * exists is that a phone call had nowhere to go.
     *
     * Read from the enum rather than listed here, so a type added later appears
     * without anybody remembering to come back. `WhatsApp` is the one it leaves
     * out, and `InteractionType::loggable()` says why.
     *
     * @return array<int, InteractionType>
     */
    public function loggableTypes(): array
    {
        return [
            InteractionType::Call,
            ...array_filter(
                InteractionType::loggable(),
                fn (InteractionType $type) => $type !== InteractionType::Call,
            ),
        ];
    }

    public function render()
    {
        return view('customers.partials.timeline', [
            'slotId' => static::SLOT_ID,
            'loggableTypes' => $this->loggableTypes(),
            'filterFormId' => "customer-{$this->customer->id}-timeline-filter-form",
            'filterUrl' => route('customers.show', $this->customer),
            'filtering' => $this->filtering(),
            'page' => static::PAGE,
            'contextAfter' => static::CONTEXT_AFTER,
            'contextBefore' => static::CONTEXT_BEFORE,
        ]);
    }

    /**
     * A `datetime-local` value in the app's own wall clock — the same naive
     * clock `occurred_at` is written in (CLAUDE.md, "Dates & timezone").
     */
    private static function moment(string $value): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)) {
            return null;
        }

        return rescue(fn () => Carbon::createFromFormat('Y-m-d\TH:i', $value, config('app.timezone')), null, false) ?: null;
    }
}
