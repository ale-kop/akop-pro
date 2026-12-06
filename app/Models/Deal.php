<?php

namespace App\Models;

use App\Actions\Deals\AskDealClosing;
use App\Enums\DealStatus;
use App\Enums\DealValueSource;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One negotiation — a **negócio** — over a product or service.
 *
 * Where it is on the board is `stage`, which the organization configures; what
 * that means is `status`, which it does not. The two are kept in step by
 * {@see moveTo()} being the only thing that writes either, and by `status` and
 * `stage_id` both being absent from `$fillable` so no `update()` anywhere can
 * reach around it. Same argument as `users.is_superadmin`: a value that must
 * not be settable from a form is one nothing settable can see.
 *
 * `status` is kept as a column rather than derived through the stage on every
 * read. Deriving it would put a join on `Customer::openDeal()`, on the
 * dashboard and on the dossier's own bucketing — all of them hot — to
 * recompute a value that changes only when somebody moves a card.
 */
class Deal extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'customer_id',
        'user_id',
        'title',
        'opened_at',
        'closed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => DealStatus::class,
            'value_source' => DealValueSource::class,
            'value_cents' => 'integer',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'stage_entered_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The deal's owner — may differ from the customer's own assignedTo, since
     * one customer can have several deals run by different salespeople.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(DealStage::class, 'stage_id');
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }

    public function agendaEntries(): HasMany
    {
        return $this->hasMany(AgendaEntry::class);
    }

    /**
     * The message a proposed value was read out of — null unless one was.
     */
    public function valueInteraction(): BelongsTo
    {
        return $this->belongsTo(Interaction::class, 'value_interaction_id');
    }

    /**
     * Open a deal already filed on the step its outcome belongs to.
     *
     * The only way to create one, and the reason it exists is that `status` is
     * not fillable: a caller that could pass it could file a deal on "Sucesso"
     * while it still counted as open. Naming the *outcome* and letting the
     * organization's ladder supply the step is what every caller actually
     * wants — the controller marking a deal won, the seeder building a demo
     * pipeline and a test setting up a fixture all ask the same question.
     *
     * It raises through {@see DealStage::requireFor()} rather than writing a
     * deal with no stage.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function start(Customer $customer, array $attributes, DealStatus $status = DealStatus::Open): self
    {
        $stage = DealStage::requireFor($status);

        // `opened_at` is NOT NULL and defaults to the obvious thing rather than
        // being asked of every caller — a deal starts when it is started. An
        // explicit one still wins, which is what the demo seeder's backdated
        // pipeline needs.
        $deal = $customer->deals()->create($attributes + ['opened_at' => now()]);

        $deal->moveTo($stage);

        return $deal;
    }

    /**
     * Move the deal to a step, and let the step decide what that means.
     *
     * The only writer of `status`, `stage_id` and `stage_entered_at`. Three
     * things happen together here or the board starts lying:
     *
     * - **`status` comes from the stage**, never from the caller. A caller
     *   passing both is a caller able to file a deal on "Sucesso" while it
     *   still counts as open.
     * - **`stage_entered_at` restarts**, because staleness is measured per step
     *   and a deal that just moved is not stale wherever it came from.
     * - **`closed_at` follows the outcome** — set when the deal reaches a
     *   terminal step, cleared when it is reopened, which happens: a deal
     *   marked lost and picked back up is one row, not two.
     */
    public function moveTo(DealStage $stage): void
    {
        $this->stage_id = $stage->getKey();
        $this->status = $stage->status;
        $this->stage_entered_at = now();
        $this->closed_at = $stage->status === DealStatus::Open ? null : now();

        $this->save();
    }

    /**
     * Record what the deal is worth, and where the figure came from.
     *
     * The source is not optional and cannot be defaulted, which is the point:
     * every caller is made to say whether a person stated this number or a
     * model proposed it. The database refuses a figure with no source and a
     * source with no figure — see `deals_value_carries_its_source`.
     */
    public function priceAt(int $cents, DealValueSource $source, ?Interaction $from = null): void
    {
        $this->value_cents = $cents;
        $this->value_source = $source;
        $this->value_interaction_id = $from?->getKey();

        $this->save();
    }

    /**
     * Whether the figure may be added up.
     *
     * A proposed value is shown next to the sentence it came from and asked
     * about; it is never summed into a pipeline total, because a competitor's
     * price quoted in passing would land in the owner's report as revenue.
     */
    public function hasStatedValue(): bool
    {
        return $this->value_cents !== null && $this->value_source?->trustworthy() === true;
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', DealStatus::Open);
    }

    /**
     * Deals that have sat on their step longer than the step allows.
     *
     * Staleness is per stage, so the comparison happens against each stage's
     * own `stale_after_days` — in one query, rather than loading the board into
     * PHP to ask {@see DealStage::isStale()} row by row. A stage carrying null is
     * never stale, which is what the closed steps carry.
     *
     * Two readers, the morning "fechou?" ({@see AskDealClosing}) and the home's
     * questions, and they must agree on what "parado" means — a deal the home
     * calls cold and the assistant never asks about is two definitions.
     *
     * The cutoff is PHP's `now()`, bound in, never Postgres's: the column is a
     * naive timestamp written in `app.timezone`, and the database's clock is
     * neither that clock nor, under `travelTo()`, the same moment.
     */
    public function scopePastItsStage(Builder $query): void
    {
        $query
            ->whereNotNull('stage_entered_at')
            ->whereHas('stage', fn (Builder $stage) => $stage
                ->whereNotNull('stale_after_days')
                ->whereRaw(
                    "deals.stage_entered_at < ?::timestamp - (deal_stages.stale_after_days || ' days')::interval",
                    [now()->toDateTimeString()],
                ));
    }

    /**
     * Puts a deal back where it was before somebody closed it by mistake.
     *
     * Through {@see moveTo()}, which stays the only writer of the stage and the
     * status, and then the step's clock is wound back to when the deal really
     * entered it: undoing "não fechou" must not make a deal that has been stuck
     * for a month look as if it had just arrived.
     */
    public function returnTo(DealStage $stage, Carbon $enteredAt): void
    {
        $this->moveTo($stage);

        $this->forceFill(['stage_entered_at' => $enteredAt])->save();
    }
}
