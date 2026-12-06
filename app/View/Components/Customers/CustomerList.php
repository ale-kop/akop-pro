<?php

namespace App\View\Components\Customers;

use App\Models\Customer;
use App\Support\Search\Unaccented;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\Component;

/**
 * The organization's customer list — the body of the customer palette
 * (`x-customers.palette`), in its dialog and on `/customers` alike.
 *
 * The search and the stage filter come from the request itself: the palette
 * sends what is in its fields as `filter[…]` and gets this slot back, already
 * filtered. The search stays on the server, not in a filter over a list sent up
 * front, because the list is capped at LIMIT: a filter in the browser can only
 * narrow what was sent, so a customer past the cap would not exist for the
 * person typing their name.
 */
class CustomerList extends Component
{
    use Renderable;

    public const SLOT_ID = 'customers-list-slot';

    /** How many customers one answer carries. The list says so when it is reached. */
    public const LIMIT = 200;

    /** The separator for a name that does not start with a letter — a number the webhook named it by. */
    public const OTHER_LETTER = '#';

    public Collection $customers;

    public Collection $colleagues;

    /** Whether there were more customers than the list carries. */
    public bool $capped;

    /**
     * `$filters` are the request's own unless given: the palette's searches
     * arrive as `filter[…]`. A customer's address gives `[]` — its query
     * string is the timeline's (`filter[around]`, `filter[search]`), and the
     * list under that customer's panel is the whole list.
     */
    public function __construct(?Collection $customers = null, ?array $filters = null)
    {
        $filters ??= request()->input('filter', []);

        // `query()` asks for one more than the list shows: exactly LIMIT
        // customers is a whole list, and only the one past it says it was cut.
        $found = $customers ?? static::query($filters);

        $this->capped = $found->count() > static::LIMIT;
        $this->customers = $found->take(static::LIMIT);
        $this->colleagues = static::colleagues($filters);
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    /**
     * Protected, as is `colleagues()`, and not for tidiness: Blade hands a
     * component's view every public method as a variable, under the method's
     * name. `colleagues()` was public with no parameters, so `$colleagues` in
     * the view was not the property but the method — `$colleagues->isEmpty()`
     * ran the query a second time on every render.
     */
    protected static function query(array $filters): Collection
    {
        return Customer::query()
            ->with(['latestInteraction', 'latestOpenDeal.stage:id,name'])
            ->withAvatar()
            ->when(
                filled($filters['search'] ?? null),
                // Accents are not part of the question here either: somebody
                // filtering for "Sonia" is looking for Sônia. See Unaccented.
                fn ($query) => Unaccented::contains($query, 'name', $filters['search']),
            )
            ->when(
                // The step belongs to the negotiation, so filtering the list by
                // one asks "who has a deal here?" rather than reading a column
                // off the person. `whereHas` and not a join: a customer with two
                // deals on the same step must appear once.
                filled($filters['stage'] ?? null),
                fn ($query) => $query->whereHas(
                    'deals',
                    fn ($deal) => $deal->where('stage_id', $filters['stage']),
                ),
            )
            ->orderBy('name')
            ->limit(static::LIMIT + 1)
            ->get();
    }

    /**
     * The viewer's own colleague threads, after the customers and apart from
     * them (README, "Colleague conversations"). Nobody else's: a thread is its
     * owner's alone. A stage filter asks about negócios, which a thread never
     * has, so it leaves this group empty.
     */
    protected static function colleagues(array $filters): Collection
    {
        if (filled($filters['stage'] ?? null) || ! auth()->user()) {
            return collect();
        }

        return Customer::threadsOf(auth()->user())
            ->with('latestInteraction')
            ->withAvatar()
            ->when(
                filled($filters['search'] ?? null),
                fn ($query) => Unaccented::contains($query, 'name', $filters['search']),
            )
            ->orderBy('name')
            ->get();
    }

    /**
     * The separator a name is listed under: its first letter with the accent
     * taken off, so Álvaro sits with Ana and not after Z. A name that starts
     * with something else ("🌸 Maria") is read from its first letter or digit;
     * a digit, or nothing at all, goes under OTHER_LETTER.
     */
    public static function letterOf(?string $name): string
    {
        if (! preg_match('/[A-Za-z0-9]/', Str::ascii((string) $name), $match)) {
            return static::OTHER_LETTER;
        }

        return ctype_alpha($match[0]) ? strtoupper($match[0]) : static::OTHER_LETTER;
    }

    /**
     * "Aguardando você": their last WhatsApp message came in and nobody
     * replied since — the oldest of those leads. Everybody else is listed
     * under the first letter of their name.
     *
     * The order inside a letter is decided here rather than by `orderBy`:
     * the database's collation may put "Álvaro" after "Zélia", and a letter's
     * rows have to read in the order its separator promises. Which customers
     * make the cap is still the database's order.
     */
    public function render()
    {
        [$awaiting, $rest] = $this->customers
            ->partition(fn (Customer $customer) => $customer->latestInteraction?->inbound() ?? false);

        $letters = $rest
            ->sortBy(fn (Customer $customer) => Str::lower(Str::ascii((string) $customer->name)))
            ->groupBy(fn (Customer $customer) => static::letterOf($customer->name))
            ->sortKeysUsing(fn (string $a, string $b) => [$a === static::OTHER_LETTER, $a] <=> [$b === static::OTHER_LETTER, $b]);

        return view('customers.partials.list', [
            'slotId' => static::SLOT_ID,
            'awaiting' => $awaiting->sortBy(fn (Customer $customer) => $customer->latestInteraction->occurred_at)->values(),
            'letters' => $letters,
            'colleagues' => $this->colleagues,
            'capped' => $this->capped,
        ]);
    }
}
