<?php

namespace App\Models;

use App\Enums\DealStatus;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * One step on an organization's board.
 *
 * The name is theirs and the outcome is the product's: every stage declares
 * which of the three invariant `DealStatus` values it lands on, and
 * {@see Deal::moveTo()} copies that onto the deal. An organization may call the
 * won step "Fechado :)" and nothing downstream notices.
 */
class DealStage extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'name',
        'status',
        'position',
        'stale_after_days',
    ];

    protected function casts(): array
    {
        return [
            'status' => DealStatus::class,
            'position' => 'integer',
            'stale_after_days' => 'integer',
        ];
    }

    /**
     * The ladder a new organization starts with.
     *
     * "Interesse" exists because a deal will be opened from a question — a
     * customer asking what something costs — and the doubtful ones need a step
     * that is not the real pipeline. Without it every "quanto custa?" lands in
     * "Negociando" and the board stops being worth looking at.
     *
     * The three `stale_after_days` that are set are set apart on purpose: a
     * month in "Negociando" is ordinary, a week in "Proposta enviada" is
     * already worth a nudge, and neither number would survive being averaged
     * into one. Closed steps are never chased.
     *
     * `BackfillDealStages` carries its own frozen copy of this list, and the
     * two are allowed to drift — a migration is a record of what happened on a
     * date, this is the current default.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function defaults(): array
    {
        return [
            ['name' => 'Interesse', 'status' => DealStatus::Open, 'position' => 1, 'stale_after_days' => 14],
            ['name' => 'Negociando', 'status' => DealStatus::Open, 'position' => 2, 'stale_after_days' => 30],
            ['name' => 'Proposta enviada', 'status' => DealStatus::Open, 'position' => 3, 'stale_after_days' => 7],
            ['name' => 'Contrato', 'status' => DealStatus::Open, 'position' => 4, 'stale_after_days' => 7],
            ['name' => 'Sucesso', 'status' => DealStatus::Won, 'position' => 5, 'stale_after_days' => null],
            ['name' => 'Não concretizado', 'status' => DealStatus::Lost, 'position' => 6, 'stale_after_days' => null],
        ];
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'stage_id');
    }

    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('position');
    }

    /**
     * The step a deal lands on when something says only which outcome it
     * reached — "marcar como ganho" names no stage, and an organization may
     * have several that close a deal the same way.
     *
     * The earliest by position, so an organization that put "Perdido para
     * concorrente" before "Sem verba" gets the one they listed first rather
     * than whichever the database happened to return.
     */
    public static function firstFor(DealStatus $status): ?self
    {
        return static::query()->where('status', $status)->ordered()->first();
    }

    /**
     * The same, for the callers that cannot carry on without one.
     *
     * Every organization gets the ladder at creation and `BackfillDealStages`
     * gave it to the ones that predate it, so a missing stage means a broken
     * organization. Raising beats returning null here because a deal filed on
     * no step is invisible on every board — an absence, which is the failure
     * shape worth making loud rather than letting it read as an empty screen.
     */
    public static function requireFor(DealStatus $status): self
    {
        return static::firstFor($status) ?? throw new RuntimeException(
            "Organization has no deal stage for status [{$status->value}]."
        );
    }

    /**
     * Whether a deal sitting here this long is worth telling somebody about.
     *
     * Null `stale_after_days` means this step is never chased, which is not the
     * same as a very large number: it is a decision, and it is what the closed
     * steps carry.
     */
    public function isStale(Deal $deal): bool
    {
        return $this->stale_after_days !== null
            && $deal->stage_entered_at?->addDays($this->stale_after_days)->isPast() === true;
    }
}
