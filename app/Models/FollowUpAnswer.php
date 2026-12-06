<?php

namespace App\Models;

use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use App\Models\Concerns\BelongsToOrganization;
use App\Services\FollowUpQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer to one question the home asked. See the migration for why the
 * answer is stored and the question is not.
 */
class FollowUpAnswer extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'customer_id',
        'user_id',
        'signal',
        'subject_id',
        'reasons',
        'action',
        'quiet_until',
        'undo',
        'undone_at',
    ];

    protected function casts(): array
    {
        return [
            'signal' => FollowUpSignal::class,
            'action' => FollowUpAction::class,
            'reasons' => 'array',
            'quiet_until' => 'datetime',
            'undo' => 'array',
            'undone_at' => 'datetime',
        ];
    }

    /**
     * The customer's own row, a colleague thread included — the queue never
     * asks about a thread, but an answer that reached one should still name it.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScope(Customer::THREADS_SCOPE);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Answers still keeping something off the queue — the reasons they list,
     * for whoever gave them ({@see FollowUpQueue}).
     */
    public function scopeQuieting(Builder $query): void
    {
        $query->whereNull('undone_at')->where('quiet_until', '>', now());
    }
}
