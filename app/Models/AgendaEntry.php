<?php

namespace App\Models;

use App\Actions\Agenda\RecordPendingRequests;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Week;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One line on a salesperson's agenda — a task to finish or an event to attend.
 *
 * It was `CustomerTask` until the second kind arrived, and the rename is the
 * point: "a task of kind event" is a sentence nobody should have to read. What
 * the two share is everything except `done` (see {@see AgendaEntryKind}), which
 * is why they share a table rather than a base class.
 *
 * **Soft-deleted, and the reason is measurement rather than recovery.** Throwing
 * an automatic entry away is how a salesperson disagrees with what the scan
 * inferred, and that is the one signal saying whether anybody is reading these
 * at all — a list nobody corrects and nobody ticks off is a feature failing
 * while every model metric reads fine. A hard delete made the disagreement
 * unreadable five minutes later.
 *
 * The consequence to know is in {@see RecordPendingRequests::known()}:
 * the scan is shown deleted entries too, because a suggestion somebody rejected
 * is exactly the one that must not come back.
 */
class AgendaEntry extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'customer_id',
        'interaction_id',
        'changed_by_interaction_id',
        'duplicate_of_id',
        'created_by',
        'kind',
        'title',
        'description',
        'due_date',
        'due_quoted',
        'start_time',
        'done',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'kind' => AgendaEntryKind::class,
            'source' => AgendaEntrySource::class,
            'done' => 'boolean',
            'due_date' => 'date',
            'due_quoted' => 'boolean',
        ];
    }

    /**
     * A date moved after the entry exists was chosen: by a person editing or
     * putting it off, or by the scan on a phrase somebody said
     * (`RecordPendingRequests::bringForward()`), the only automatic writer of
     * this column after creation. Here so no path that moves it can forget.
     */
    protected static function booted(): void
    {
        static::updating(function (self $entry) {
            if ($entry->isDirty('due_date') && $entry->due_date) {
                $entry->due_quoted = true;
            }
        });
    }

    /**
     * `start_time` is deliberately **not** cast.
     *
     * The column is a bare `time`, and every Carbon cast would attach a date to
     * it — today's, silently, wherever the model happens to be read. That is the
     * exact shape of bug `ConnectWhatsappAccount::tokenExpiresAt()` hit: a value
     * that is right on screen and wrong the moment anything compares it. The day
     * lives in `due_date` and nowhere else; this is a clock face, so it comes
     * back as one.
     */
    public function time(): ?string
    {
        return $this->start_time ? mb_substr($this->start_time, 0, 5) : null;
    }

    /**
     * "05/09" · "05/09 às 15:00" — the entry's moment, as a person says it.
     */
    public function whenLabel(): ?string
    {
        if (! $this->due_date) {
            return null;
        }

        $day = $this->due_date->format('d/m');

        return $this->time() ? "{$day} às {$this->time()}" : $day;
    }

    /**
     * "Sexta-feira, 04/09 às 15:00" — the long form, for the entry opened on its own
     * (the modal), where there is room to say the weekday.
     */
    public function dayLabel(): ?string
    {
        if (! $this->due_date) {
            return null;
        }

        $day = Str::ucfirst($this->due_date->translatedFormat('l, d/m'));

        return $this->time() ? "{$day} às {$this->time()}" : $day;
    }

    /**
     * Whether "concluída" applies. Delegated to the enum so the panel, the
     * controller and the check constraint cannot come to different conclusions.
     *
     * Note what this is **not** needed for: filtering "what is still open" is
     * just `where('done', false)`, and it is complete without a clause about
     * kinds. `agenda_entries_events_are_never_done` is what makes it complete —
     * an event's `done` is false and cannot be anything else — so adding
     * `orWhere('kind', Event)` next to it reads as a second rule and is a
     * no-op.
     */
    public function completable(): bool
    {
        return $this->kind->completable();
    }

    /**
     * Whether the date is one the scan filled in because nobody said one
     * (`RecordPendingRequests::DEFAULT_DUE_DAYS`). Nothing can be late against
     * it: it is a place on the agenda, not a promise anybody made.
     */
    public function dueWasGuessed(): bool
    {
        return $this->source === AgendaEntrySource::Auto && ! $this->due_quoted;
    }

    /**
     * Only a date somebody said counts as said, as a query: the twin of
     * {@see dueWasGuessed()} for a reader that selects rather than renders.
     */
    public function scopeDayWasSaid(Builder $query): void
    {
        $query->where(fn (Builder $entry) => $entry
            ->where('source', '!=', AgendaEntrySource::Auto->value)
            ->orWhere('due_quoted', true));
    }

    /**
     * The day has gone by with nothing ticked, whoever chose the day.
     */
    public function pastItsDay(): bool
    {
        return $this->completable()
            && ! $this->done
            && $this->due_date
            && $this->due_date->isPast()
            && ! $this->due_date->isToday();
    }

    /**
     * A commitment late against a day somebody actually set.
     *
     * Events are never overdue: one that did not happen is not a debt, it is a
     * day gone by. Saying otherwise would fill a salesperson's morning with
     * meetings they already attended.
     *
     * **Nor is an entry whose day the scan filled in**: 14 of the 16 entries
     * audited on 2026-11-08 carried the three-day fallback, and calling those
     * late accuses somebody of missing a deadline nobody set.
     */
    public function overdue(): bool
    {
        return $this->pastItsDay() && ! $this->dueWasGuessed();
    }

    /**
     * What today owes: every commitment due today or earlier and not finished,
     * plus the events happening today.
     *
     * The two halves have different lower bounds and that is the whole rule. An
     * unfinished commitment carries over — that is what a deadline is. An event
     * does not: yesterday's meeting is over whether or not anybody went.
     *
     * **The first half is {@see AgendaEntryKind::completableCases()} and never a
     * list of kinds written out here.** Written out is what it was, as
     * `kind = task`, from before promises existed — so a promise read out of the
     * customer's own words ("te respondo segunda"), given a deadline and shown
     * on the calendar, was filtered out of the one place the product speaks
     * first. The half of the feature nobody else does was the half nobody was
     * told about, and it read as the scan not working.
     */
    public function scopeOnTheDayOf(Builder $query, Carbon $day): void
    {
        $query
            ->whereNotNull('due_date')
            ->where(fn (Builder $entry) => $entry
                ->where(fn (Builder $owed) => $owed
                    ->whereIn('kind', AgendaEntryKind::completableCases())
                    ->where('done', false)
                    ->whereDate('due_date', '<=', $day))
                ->orWhere(fn (Builder $event) => $event
                    ->where('kind', AgendaEntryKind::Event)
                    ->whereDate('due_date', $day)));
    }

    /**
     * Due by the end of the week containing $day, overdue entries included.
     */
    public function scopeInTheWeekOf(Builder $query, Carbon $day): void
    {
        $query
            ->whereNotNull('due_date')
            ->where('due_date', '<=', $day->copy()->endOfWeek(Week::ENDS_ON));
    }

    /**
     * The order an agenda is read in: by day, then by the clock inside the day.
     *
     * PostgreSQL sorts NULLs last on an ascending order, which is exactly what
     * is wanted here — an entry with an hour is a fixed point in the day and
     * belongs before the ones that can happen any time.
     */
    public function scopeInAgendaOrder(Builder $query): void
    {
        $query->orderBy('due_date')->orderBy('start_time')->orderBy('id');
    }

    /**
     * Everything except what the scan flagged as something it had read before.
     *
     * **It belongs on the aggregate read-outs and nowhere else.** The morning
     * digest, the calendar and the dashboard answer "what does today ask of
     * me", and the same commitment counted twice there is noise that makes the
     * whole list less worth opening — the failure the digest replaced
     * `clientes_parados` to avoid. The customer's own agenda panel does *not*
     * use this: the row is shown there, saying what it looks like a copy of,
     * because that is the one screen where somebody is looking at this customer
     * and can answer the question. A flag nobody can see is the silent
     * suppression this column exists to replace.
     */
    public function scopeNotADuplicate(Builder $query): void
    {
        $query->whereNull('duplicate_of_id');
    }

    /**
     * The entry the scan believes this one restates — a **suspicion**, not a
     * fact, and always somebody else's to confirm.
     *
     * Null means either that nothing looked like it or that a person has
     * already said the two are different things, and those are deliberately the
     * same state: once the question is answered there is nothing left to ask,
     * and a column remembering that it was once asked would put the row back in
     * front of somebody who has already dealt with it.
     */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    /**
     * The later readings that look like copies of this one.
     */
    public function duplicates(): HasMany
    {
        return $this->hasMany(self::class, 'duplicate_of_id');
    }

    /**
     * The entry's own customer, a colleague thread included: whoever reached
     * the entry was already allowed to, and a `with('customer')` that came back
     * null for a thread would break every screen that names it. Readers that
     * list entrys for a person constrain the customer to that person
     * (`Customer::visibleTo()`, `assigned_to`), never this relation.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScope(Customer::THREADS_SCOPE);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The message this came out of — set only on an entry the conversation scan
     * wrote, and the thing that answers "why is this on my agenda?".
     *
     * Nullable in both directions: an entry somebody typed has no message
     * behind it, and a deleted interaction releases the row rather than taking
     * the commitment with it.
     */
    public function interaction(): BelongsTo
    {
        return $this->belongsTo(Interaction::class);
    }

    /** The customer's own words the scan appends to what it writes: “…”, last. */
    private const QUOTE = '/\s*“[^”]*”\s*$/u';

    /**
     * The description as this person may read it.
     *
     * The scan ends what it writes with the customer's words, quoted
     * (`RecordPendingRequests::describe()`, `RecordAppointments`), and those
     * words are the message's: its line owner's (AGENTS.md, "A WhatsApp
     * message's words are its line owner's"). Anybody else — the
     * administrator, a colleague on the team calendar — reads the rest of the
     * description without them (owner's decision, 2026-11-10), the way a
     * highlight's quote is withheld (`ConversationHighlight::quoteVisibleTo()`).
     * The reader needs `interaction` loaded, or each entry asks for its message.
     */
    public function descriptionFor(?User $viewer): ?string
    {
        if (! $this->hidesQuoteFrom($viewer)) {
            return $this->description;
        }

        $kept = trim((string) preg_replace(self::QUOTE, '', (string) $this->description));

        return $kept === '' ? null : $kept;
    }

    /**
     * Whether this person is shown the description without its quote. Only
     * what the scan wrote out of a message; a deleted message hides it from
     * everybody, since nobody is left whose words they were.
     */
    public function hidesQuoteFrom(?User $viewer): bool
    {
        return $this->source === AgendaEntrySource::Auto
            && filled($this->description)
            && preg_match(self::QUOTE, $this->description) === 1
            && ! ($this->interaction?->textVisibleTo($viewer) ?? false);
    }

    /**
     * What somebody who cannot see the quote saves: their own text with the
     * quote put back, so editing the title of a task does not erase the
     * customer's words for the person who may read them.
     */
    public function keepingTheQuoteFrom(?User $viewer, ?string $submitted): ?string
    {
        if (! $this->hidesQuoteFrom($viewer) || ! preg_match(self::QUOTE, (string) $this->description, $quote)) {
            return $submitted;
        }

        return trim(trim((string) $submitted)."\n\n".trim($quote[0]));
    }
}
