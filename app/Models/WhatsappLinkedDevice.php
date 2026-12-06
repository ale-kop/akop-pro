<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A seller's WhatsApp read by the direct connection, the linked-device channel. What
 * Laravel knows about the device; the credentials never leave the sidecar.
 *
 * `ended` is absorbing: a device that ended is never revived by a later event
 * from the sidecar, and pairing again is a new row
 * (direct-connection/README.md, "Session lifecycle").
 */
class WhatsappLinkedDevice extends Model
{
    use BelongsToOrganization;

    public const STATUS_PAIRING = 'pairing';

    public const STATUS_ENDED = 'ended';

    /** What a sidecar status may change a row to; `ended` is set by `end()` alone. */
    public const SIDECAR_STATUSES = ['pairing', 'connected', 'reconnecting', 'paused', 'degraded'];

    /** The sidecar stopped reading; `stop_reason` says why. */
    public const STOPPED_STATUSES = ['paused', 'degraded'];

    /** What the sidecar calls a stop of the whole fleet, the one stop that resumes by itself. */
    public const FLEET_STOP = 'fleet_stop';

    /** The columns' own defaults, so a row just created reads as one read back. */
    protected $attributes = [
        'status' => self::STATUS_PAIRING,
        'business' => false,
        'imports_history' => true,
        'events_read_seq' => 0,
        'triage_state' => 'none',
    ];

    protected $fillable = [
        'organization_id',
        'user_id',
        'phone',
        'status',
        'platform',
        'business',
        'triage_state',
        'triage_expires_at',
        'imports_history',
        'canary_sent_at',
        'canary_seen_at',
        'paired_at',
        'last_connected_at',
        'last_disconnected_at',
        'last_disconnect_code',
        'risk_notice_version',
        'risk_acknowledged_at',
        'events_read_seq',
    ];

    protected function casts(): array
    {
        return [
            'business' => 'boolean',
            'imports_history' => 'boolean',
            'triage_expires_at' => 'datetime',
            'canary_sent_at' => 'datetime',
            'canary_seen_at' => 'datetime',
            'paired_at' => 'datetime',
            'last_connected_at' => 'datetime',
            'last_disconnected_at' => 'datetime',
            'risk_acknowledged_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(WhatsappLinkedDeviceEvent::class);
    }

    public function scopeLive(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    public function isEnded(): bool
    {
        return $this->ended_at !== null;
    }

    /**
     * Stopped with the rest of the fleet: `Fleet::resumeAll()` in the sidecar
     * brings exactly these back, so the seller has nothing to do — and
     * disconnecting would end a device the resume was about to revive.
     */
    public function isHeldByFleetStop(): bool
    {
        return in_array($this->status, self::STOPPED_STATUSES, true) && $this->stop_reason === self::FLEET_STOP;
    }

    /**
     * Ends the device, once. The columns are outside `$fillable` on purpose:
     * an `update()` from a sidecar status must never be able to end — or, worse,
     * un-end — a device.
     */
    public function end(string $by, ?string $reason = null, ?string $unlinkOutcome = null): void
    {
        if ($this->isEnded()) {
            return;
        }

        $this->forceFill([
            'status' => self::STATUS_ENDED,
            'ended_at' => now(),
            'ended_by' => $by,
            'end_reason' => $reason,
            'unlink_outcome' => $unlinkOutcome,
        ])->save();
    }

    /** What confirmed the unlink, once it was asked; recorded on an already-ended row too. */
    public function confirmUnlink(string $outcome): void
    {
        $this->forceFill(['unlink_outcome' => $outcome])->save();
    }

    public function record(string $type, array $data = [], ?int $code = null, ?int $seq = null, mixed $at = null): void
    {
        $attributes = [
            'organization_id' => $this->organization_id,
            'type' => $type,
            'code' => $code,
            'data' => $data ?: null,
            'occurred_at' => $at ?? now(),
        ];

        // A sidecar event is numbered, and reading the trail twice must not
        // copy it twice; one Laravel records itself has no number to repeat.
        $seq === null
            ? $this->events()->create($attributes)
            : $this->events()->createOrFirst(['seq' => $seq], $attributes);
    }
}
