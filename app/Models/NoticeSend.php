<?php

namespace App\Models;

use App\Enums\AssistantNotice;
use App\Enums\NoticeSendOutcome;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to send a salesperson a proactive notice. See the migration.
 */
class NoticeSend extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'user_id',
        'notice',
        'customer_id',
        'outcome',
        'wa_message_id',
        'opened_at',
        'opened_after_login',
    ];

    protected function casts(): array
    {
        return [
            'notice' => AssistantNotice::class,
            'outcome' => NoticeSendOutcome::class,
            'opened_at' => 'datetime',
            'opened_after_login' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
