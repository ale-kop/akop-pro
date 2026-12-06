<?php

namespace App\Models;

use App\Enums\SupportAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of AKOP Pro's own support record.
 *
 * **Deliberately without `BelongsToOrganization`.** `organization_id` here says
 * *which organization was entered*, not which tenant owns the row — the row is
 * ours. Adding the concern would put the log under the global scope and hide
 * every other organization's entries from whoever is reading, which is the
 * exact opposite of what an audit trail is for.
 *
 * Append-only: `UPDATED_AT` is null because the table has no such column, and
 * nothing in the app updates or deletes one.
 */
class SuperadminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'superadmin_audit_log';

    protected $fillable = [
        'user_id', 'actor_email', 'organization_id', 'organization_name', 'visit_id',
        'action', 'method', 'path', 'route_name', 'status', 'payload_keys',
        'ip', 'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'action' => SupportAction::class,
            'payload_keys' => 'array',
            'status' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
