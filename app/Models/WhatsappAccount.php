<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A customer's WhatsApp assets, connected through Meta-hosted Embedded Signup.
 * One record per WABA.
 *
 * The account holds what belongs to the WABA — token, webhook subscription, who
 * connected it. The numbers live in `whatsapp_numbers`, one per salesperson.
 */
class WhatsappAccount extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'user_id',
        'waba_id',
        'business_id',
        'access_token',
        'token_expires_at',
        'subscribed_at',
    ];

    protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'subscribed_at' => 'datetime',
        ];
    }

    /**
     * Who completed Embedded Signup. Not necessarily who does the talking —
     * for that, each number's `user_id` is what counts.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function numbers(): HasMany
    {
        return $this->hasMany(WhatsappNumber::class);
    }

    /**
     * Expired token: every send through the Cloud API will fail, even while the
     * webhook keeps arriving normally. Null means a system token with no expiry
     * — the expected case from Embedded Signup.
     */
    public function tokenExpired(): bool
    {
        return $this->token_expires_at?->isPast() ?? false;
    }

    /**
     * Marks the token as dead right now.
     *
     * It exists because calendar-based detection does not cover everything: a
     * token revoked by the customer, a permission withdrawn in Meta's app or an
     * invalidation for security kill the token without touching
     * `token_expires_at` — and a system token has a null `token_expires_at`, so
     * `tokenExpired()` would answer "no" forever. What finds out is the first
     * send that gets a 190; from there we record the date so the badge, the
     * scheduled command and the e-mail warning start seeing what the Cloud API
     * already knows.
     */
    public function markTokenExpired(): void
    {
        if ($this->tokenExpired()) {
            return;
        }

        $this->forceFill(['token_expires_at' => now()])->save();
    }

    /**
     * Accounts whose token has expired or expires by `$limit`, across all
     * organizations — the read done by the scheduled command, which runs with
     * no tenant.
     *
     * On PostgreSQL it goes through the SECURITY DEFINER function created in the
     * add_whatsapp_account_expiring_token_resolver migration, which returns only
     * organization, waba_id and expiry. See the comment on organizationIdForWaba:
     * same reason, same care.
     *
     * @return Collection<int, object{organization_id: int, waba_id: string, token_expires_at: Carbon}>
     */
    public static function expiringBefore(DateTimeInterface $limit): Collection
    {
        $rows = DB::connection()->getDriverName() === 'pgsql'
            ? collect(DB::select('SELECT * FROM whatsapp_accounts_expiring_before(?)', [
                Carbon::instance($limit)->toDateTimeString(),
            ]))
            : static::withoutGlobalScopes()
                ->whereNotNull('token_expires_at')
                ->where('token_expires_at', '<=', $limit)
                ->orderBy('token_expires_at')
                ->get(['organization_id', 'waba_id', 'token_expires_at']);

        return $rows->map(fn ($row) => (object) [
            'organization_id' => (int) $row->organization_id,
            'waba_id' => (string) $row->waba_id,
            'token_expires_at' => Carbon::parse($row->token_expires_at),
        ]);
    }

    /**
     * Whether the organization's WABAs are split across more than one Meta
     * Business Portfolio. Coexistence numbers each become their own WABA, and a
     * Business Portfolio can hold up to 20 of them — but only if every
     * salesperson's Embedded Signup selected the company's own portfolio rather
     * than defaulting to a fresh personal one. A stray `business_id` is the
     * signal that the latter happened, silently, with no error from Meta.
     */
    public static function hasMixedBusinessIds(): bool
    {
        return static::query()->whereNotNull('business_id')->distinct()->count('business_id') > 1;
    }

    /**
     * The most common `business_id` among the organization's WABAs — the
     * portfolio to treat as "the right one" when flagging the rest.
     */
    public static function primaryBusinessId(): ?string
    {
        return static::query()
            ->whereNotNull('business_id')
            ->select('business_id')
            ->selectRaw('count(*) as aggregate')
            ->groupBy('business_id')
            ->orderByDesc('aggregate')
            ->value('business_id');
    }

    /**
     * Which organization a WABA belongs to — the only read of this table done
     * outside a tenant (public webhook, see the ProcessWhatsAppWebhook job).
     *
     * On PostgreSQL it goes through the SECURITY DEFINER function created in the
     * add_whatsapp_account_organization_resolver migration: without
     * app.organization_id set, RLS would return zero rows and the event would be
     * dropped. It exposes only the organization_id — token and customer data stay
     * entirely under the policy.
     */
    public static function organizationIdForWaba(string $wabaId): ?int
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $id = DB::selectOne(
                'SELECT whatsapp_account_organization_id(?) AS organization_id',
                [$wabaId],
            )?->organization_id;

            return $id === null ? null : (int) $id;
        }

        // SQLite (dev/tests) has no RLS: the global scope is the only barrier.
        return static::withoutGlobalScopes()
            ->where('waba_id', $wabaId)
            ->oldest('id')
            ->value('organization_id');
    }
}
