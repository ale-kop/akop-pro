<?php

namespace App\Models;

use App\Enums\HighlightKind;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One thing that stood out in a conversation. See the migration for why it is
 * stored, what makes it current and why "Não é isso" soft-deletes it.
 */
class ConversationHighlight extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'customer_id',
        'interaction_id',
        'kind',
        'text',
        'quote',
        'due_on',
        'resolved_at',
        'resolved_by_interaction_id',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'kind' => HighlightKind::class,
            'due_on' => 'date',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * The highlight's own customer, a colleague thread included — the scan
     * never writes one for a thread, but whoever reached the row should still
     * be able to name it.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScope(Customer::THREADS_SCOPE);
    }

    public function interaction(): BelongsTo
    {
        return $this->belongsTo(Interaction::class);
    }

    /** A dated "Prazo" stays in view this long past its day — "o dia 20 passou" is still worth a look. */
    public const DUE_GRACE_DAYS = 7;

    /** However recently the customer last wrote, nothing undated outlives this. */
    public const CEILING_DAYS = 90;

    /**
     * Still worth putting in front of somebody: not resolved by a later
     * reading, and inside its kind's window ({@see HighlightKind::freshForDays()}).
     *
     * **The window is counted back from the customer's last message, not from
     * today.** Counted from today, "Atenção: achou caro" disappeared in the
     * second week of silence — exactly when the home asks about that customer.
     * What the customer said before going quiet is what stays in view; once
     * they write again, the window moves with them. A ceiling counted from
     * today ({@see CEILING_DAYS}) keeps a customer who never writes again from
     * keeping their objections forever.
     *
     * A "Prazo" with a day is current until a week past it.
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('resolved_at')->where(function (Builder $current) {
            foreach (HighlightKind::cases() as $kind) {
                $days = $kind->freshForDays();

                $current->orWhere(function (Builder $one) use ($kind, $days) {
                    $one->where('kind', $kind);

                    if ($days === null) {
                        return;
                    }

                    $recent = fn (Builder $said) => $said
                        ->where('occurred_at', '>=', now()->subDays(self::CEILING_DAYS))
                        ->where('occurred_at', '>=', self::lastWordsLess($days));

                    if ($kind === HighlightKind::Timing) {
                        $one->where(fn (Builder $timing) => $timing
                            ->whereDate('due_on', '>=', today()->subDays(self::DUE_GRACE_DAYS))
                            ->orWhere(fn (Builder $undated) => $undated
                                ->whereNull('due_on')
                                ->whereHas('interaction', $recent)));

                        return;
                    }

                    $one->whereHas('interaction', $recent);
                });
            }
        });
    }

    /**
     * The customer's last inbound message, `$days` back — a subquery against
     * the message the highlight cites, so the whole home list is one query.
     * Plain `DB::table` under an alias, since the outer query is already
     * `interactions`; the RLS policy applies to it all the same.
     */
    private static function lastWordsLess(int $days): QueryBuilder
    {
        return DB::table('interactions as inbound')
            ->selectRaw("max(inbound.occurred_at) - make_interval(days => {$days})")
            ->whereColumn('inbound.customer_id', 'interactions.customer_id')
            ->where('inbound.metadata->direction', 'in');
    }

    /**
     * How many of each kind a list of one customer's highlights carries: the
     * page, the prompts and the scan's "Já destacado" alike.
     *
     * Per kind, because three of them never go stale on their own
     * ({@see HighlightKind::freshForDays()}): newest-first under one cap, a busy
     * fortnight of "Atenção" would push "O que quer" out of every list, and a
     * customer with years of history would grow a list nobody reads. A fifth
     * is not lost — it is a row, and comes back when a newer one is resolved
     * or refused.
     */
    public const SHOWN_PER_KIND = 4;

    /**
     * The newest {@see SHOWN_PER_KIND} of each kind, newest first, by when they
     * were said and then by id. Expects `interaction` loaded.
     *
     * @param  Collection<int, self>  $highlights
     * @return Collection<int, self>
     */
    public static function newestPerKind(Collection $highlights, int $perKind = self::SHOWN_PER_KIND): Collection
    {
        return $highlights
            ->sortBy([
                fn (self $a, self $b) => $b->interaction?->occurred_at <=> $a->interaction?->occurred_at,
                fn (self $a, self $b) => $b->getKey() <=> $a->getKey(),
            ])
            ->groupBy(fn (self $highlight) => $highlight->kind->value)
            ->flatMap(fn (Collection $ofKind) => $ofKind->take($perKind))
            ->sortBy([
                fn (self $a, self $b) => $b->interaction?->occurred_at <=> $a->interaction?->occurred_at,
                fn (self $a, self $b) => $b->getKey() <=> $a->getKey(),
            ])
            ->values();
    }

    /** The day the customer said it, as the screens print it ({@see day()}). */
    public function saidOn(): ?string
    {
        return self::day($this->interaction?->occurred_at);
    }

    /** A "Prazo"'s day, as the screens print it — "Prazo · 20/11", no "até": "só começo em janeiro" is not a deadline. */
    public function dueOn(): ?string
    {
        return self::day($this->due_on);
    }

    /**
     * "05/11", or "05/11/2025" when it is not this year — a list that mixes
     * months of silence must not read last year's objection as this week's.
     */
    public static function day(?Carbon $date): ?string
    {
        return $date?->format($date->isCurrentYear() ? 'd/m' : 'd/m/Y');
    }

    /**
     * Whether the exact words may be shown to this person.
     *
     * Two conditions. The message's words are its line owner's
     * ({@see Interaction::textVisibleTo()}) — the highlight's own line is the
     * model's and goes wherever the customer does, as a task's description
     * does, but a verbatim quote is the message itself. And the message must
     * still say them: an edit or an "apagar para todos" took the words back,
     * and a quote kept here would go on showing them.
     */
    public function quoteVisibleTo(?User $viewer): bool
    {
        $message = $this->interaction;

        return $message !== null
            && $message->textVisibleTo($viewer)
            && self::contains((string) $message->content, $this->quote);
    }

    /**
     * Whether the message still says `$quote` — the read-time check behind
     * {@see quoteVisibleTo()}. Word for word, accents, case and punctuation
     * aside, and on word boundaries: "sim" is not in "Assim fica difícil".
     */
    public static function contains(string $content, string $quote): bool
    {
        return self::occurrences($content, $quote) !== [];
    }

    /**
     * Whether `$quote` may be written as what the customer said — the stricter,
     * write-time check (`PendingRequestService::normalizeHighlights()`).
     *
     * On top of {@see contains()}:
     *
     * - **three words at least, or a whole clause.** The bug was a fragment
     *   cut out of a longer sentence ("ok" out of "ok obrigado"); a short
     *   clause quoted whole — "Achei caro" out of "Achei caro, sinceramente." —
     *   is the customer's own sentence. Punctuation and line breaks bound a
     *   clause.
     * - **no negation right against it**, before or after, within the clause:
     *   "achei caro" out of "Não achei caro" or "Achei caro não" says the
     *   opposite of what it is filed as. Punctuation ends the clause, so the
     *   "Não," that answers a question in "Não, pode mandar o contrato" does not
     *   count.
     */
    public static function quotes(string $content, string $quote): bool
    {
        $short = count(self::words($quote)) < 3;
        $tokens = self::tokens($content);

        foreach (self::occurrences($content, $quote) as [$first, $last]) {
            $before = $tokens[$first - 1] ?? self::BREAK;
            $after = $tokens[$last + 1] ?? self::BREAK;

            if ($short && ($before !== self::BREAK || $after !== self::BREAK)) {
                continue;
            }

            if (! in_array($before, self::NEGATIONS, true) && ! in_array($after, self::NEGATIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /** Folded (`Str::ascii`), so "não" is "nao". */
    private const NEGATIONS = ['nao', 'n', 'nem', 'nunca', 'jamais'];

    /** What a run of punctuation becomes among the tokens: the end of a clause. */
    private const BREAK = '|';

    /**
     * Every place the quote's words appear in a row in the message, as the
     * first and last token positions.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private static function occurrences(string $content, string $quote): array
    {
        $needle = self::words($quote);

        if ($needle === []) {
            return [];
        }

        $tokens = self::tokens($content);
        $positions = array_keys(array_filter($tokens, fn (string $token) => $token !== self::BREAK));
        $found = [];

        for ($i = 0; $i + count($needle) <= count($positions); $i++) {
            $run = array_map(fn (int $at) => $tokens[$at], array_slice($positions, $i, count($needle)));

            if ($run === $needle) {
                $found[] = [$positions[$i], $positions[$i + count($needle) - 1]];
            }
        }

        return $found;
    }

    /**
     * @return array<int, string>
     */
    private static function words(string $text): array
    {
        return array_values(array_filter(self::tokens($text), fn (string $token) => $token !== self::BREAK));
    }

    /**
     * The text as lowercase ASCII words, with each run of punctuation (or a
     * line break) kept as one {@see BREAK}.
     *
     * @return array<int, string>
     */
    private static function tokens(string $text): array
    {
        preg_match_all('/[a-z0-9]+|[.,;:!?\n]+/', mb_strtolower(Str::ascii($text)), $matches);

        return array_map(fn (string $token) => ctype_alnum($token) ? $token : self::BREAK, $matches[0]);
    }
}
