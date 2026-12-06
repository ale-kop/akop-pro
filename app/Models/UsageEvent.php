<?php

namespace App\Models;

use App\Enums\UsageFeature;
use App\Enums\UsageKind;
use App\Enums\UsagePayer;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One billable act: an AI call, or an outbound WhatsApp message.
 *
 * Append-only by intent — a row is a record of something that happened and was
 * paid for, so nothing in the app updates or deletes one. See the create
 * migration for why the cost is frozen here instead of computed on read.
 */
class UsageEvent extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'user_id', 'feature', 'kind', 'payer',
        'provider', 'model', 'units', 'cost_micros', 'currency', 'price_version',
        'invocation_id', 'experiment', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'feature' => UsageFeature::class,
            'kind' => UsageKind::class,
            'payer' => UsagePayer::class,
            'units' => 'array',
            'cost_micros' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
