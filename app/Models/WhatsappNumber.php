<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\WhatsApp\PhoneNumber;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A phone number inside a WABA.
 *
 * In Coexistence the norm is one number per salesperson — this row is what says
 * which number the conversation came in through and whose it is.
 */
class WhatsappNumber extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'whatsapp_account_id',
        'user_id',
        'phone_number_id',
        'display_phone_number',
        'verified_name',
        'last_event_at',
    ];

    protected function casts(): array
    {
        return [
            'last_event_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id');
    }

    /**
     * The salesperson who answers for this number.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOwnedBy(Builder $query, User|int $user): void
    {
        $query->where('user_id', $user instanceof User ? $user->id : $user);
    }

    public function label(): string
    {
        return $this->display_phone_number ?: $this->phone_number_id;
    }

    /**
     * The member of this organization whose verified login handset is this
     * line — the only person it may belong to.
     *
     * `user_id` on the number becomes `user_id` on every message that comes
     * through it, and that decides who reads the words
     * (`Interaction::textVisibleTo()`). So it is never chosen: not by an
     * administrator (the reassignment screen is gone) and not by whoever
     * happened to connect a WABA that carries other people's numbers. It is
     * whoever proved they hold the phone. `PairSellerNumber::bind()` asks the
     * same question from the other side, when a handset is paired.
     *
     * Read inside the tenant: `users` carries the organization scope, which is
     * what keeps a member of another organization holding the same number from
     * being found here.
     */
    public function handsetHolder(): ?User
    {
        $variants = PhoneNumber::variants($this->display_phone_number);

        if ($variants === []) {
            return null;
        }

        return User::whatsappVerified()
            ->whereIn('whatsapp_number', $variants)
            ->oldest('id')
            ->first();
    }

    /**
     * Marks that this number just showed a sign of life — any webhook change
     * addressed to it, not only an inbound message. `token_expires_at` cannot
     * see the connection dropping from the app not being reopened on the phone
     * every ≤14 days; this is the signal that catches it instead.
     */
    public function touchLastEvent(): void
    {
        $this->forceFill(['last_event_at' => now()])->saveQuietly();
    }

    /**
     * Numbers with no webhook activity since `$limit`, across every
     * organization — the read done by the scheduled command, which runs with
     * no tenant.
     *
     * On PostgreSQL it goes through the SECURITY DEFINER function created in
     * the add_whatsapp_numbers_silent_since_resolver migration, which returns
     * only organization, phone number and the last event's timestamp. See the
     * comment on organizationIdForPhoneNumber: same reason, same care.
     *
     * A number with no `last_event_at` at all has never shown a sign of life to
     * begin with — there is no baseline to call it "gone quiet", so it is left
     * out rather than flagged from day one.
     *
     * @return Collection<int, object{organization_id: int, phone_number_id: string, display_phone_number: ?string, last_event_at: Carbon}>
     */
    public static function silentSince(DateTimeInterface $limit): Collection
    {
        $rows = DB::connection()->getDriverName() === 'pgsql'
            ? collect(DB::select('SELECT * FROM whatsapp_numbers_silent_since(?)', [
                Carbon::instance($limit)->toDateTimeString(),
            ]))
            : static::withoutGlobalScopes()
                ->whereNotNull('last_event_at')
                ->where('last_event_at', '<=', $limit)
                ->orderBy('last_event_at')
                ->get(['organization_id', 'phone_number_id', 'display_phone_number', 'last_event_at']);

        return $rows->map(fn ($row) => (object) [
            'organization_id' => (int) $row->organization_id,
            'phone_number_id' => (string) $row->phone_number_id,
            'display_phone_number' => $row->display_phone_number !== null ? (string) $row->display_phone_number : null,
            'last_event_at' => Carbon::parse($row->last_event_at),
        ]);
    }

    /**
     * Which organization a number belongs to — a read done outside a tenant, in
     * the Embedded Signup conflict check. See the SECURITY DEFINER function in
     * add_whatsapp_number_organization_resolver and the equivalent note on
     * WhatsappAccount::organizationIdForWaba().
     */
    public static function organizationIdForPhoneNumber(string $phoneNumberId): ?int
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $id = DB::selectOne(
                'SELECT whatsapp_number_organization_id(?) AS organization_id',
                [$phoneNumberId],
            )?->organization_id;

            return $id === null ? null : (int) $id;
        }

        // SQLite (dev/tests) has no RLS: the global scope is the only barrier.
        return static::withoutGlobalScopes()
            ->where('phone_number_id', $phoneNumberId)
            ->value('organization_id');
    }
}
