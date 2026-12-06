<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A link a line's owner issued so somebody else can read a selection of their
 * messages with one customer. See the migration for why it holds hashes and
 * never text, and `ConversationSharing` for everything it is used for.
 */
class ConversationShare extends Model
{
    use BelongsToOrganization;

    /** No permanent links: a bearer credential in a forwardable chat. */
    public const TTL_HOURS = 24;

    protected $fillable = [
        'organization_id',
        'customer_id',
        'user_id',
        'token_hash',
        'items',
        'expires_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeLive(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isLive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /**
     * The organization a link's token belongs to, read with no tenant.
     *
     * Through `akop_conversation_share_organization_id`, the one door past the
     * policy for this table: the visitor has no tenant, or somebody else's. The
     * link itself — expiry, revocation, owner — is read inside that tenant
     * afterwards, never here.
     */
    public static function organizationIdFor(string $tokenHash): ?int
    {
        $id = DB::selectOne(
            'SELECT akop_conversation_share_organization_id(?) AS organization_id',
            [$tokenHash],
        )?->organization_id;

        return $id === null ? null : (int) $id;
    }
}
