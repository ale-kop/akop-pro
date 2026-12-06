<?php

namespace App\Models;

use App\Actions\Onboarding\AdvanceWhatsappOnboarding;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * The organization's permanent join link.
 *
 * One live code per organization, rotated rather than expired — the reasoning
 * is in the create migration. What lives here is the code's two audiences: a
 * browser opening `/entrar/{code}` and a handset sending `ENTRAR <code>` to
 * AKOP Pro's WhatsApp. Both arrive with no tenant, which is what
 * `organizationIdFor()` exists to solve.
 */
class OrganizationInvite extends Model
{
    use BelongsToOrganization;

    /**
     * Long enough to be a credential rather than a guess: 12 characters from a
     * 30-symbol alphabet is a shade over 58 bits, which is not brute-forced
     * through a throttled HTTP endpoint.
     */
    public const CODE_LENGTH = 12;

    /**
     * The same alphabet `PairSellerNumber` uses, for the same reason and one
     * more. No O/0/I/1/S/5, because this code gets read aloud, forwarded as a
     * screenshot and typed into a phone keyboard — and a join that fails on a
     * misread character is a support ticket about a link that "does not work".
     * The second reason is that every symbol here is URL-safe and survives a
     * `wa.me?text=` round trip untouched.
     */
    public const ALPHABET = 'ABCDEFGHJKLMNPQRTUVWXYZ2346789';

    protected $fillable = [
        'organization_id',
        'code',
        'created_by',
        'revoked_at',
        'join_count',
        'last_joined_at',
    ];

    protected function casts(): array
    {
        return [
            'revoked_at' => 'datetime',
            'last_joined_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * `withTrashed()` for the same reason `historyImportDecidedBy` does it: the
     * person who created the link may have since left the team, and "created by
     * a removed administrator" is a more useful answer than a blank.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function scopeLive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function isLive(): bool
    {
        return $this->revoked_at === null;
    }

    /**
     * Which organization a code belongs to — the one read of this table that
     * happens with no tenant, from a public page or a stranger's handset.
     *
     * Goes through the SECURITY DEFINER function created in
     * `add_organization_invite_resolver`; without it RLS returns zero rows and
     * a perfectly valid link reads as a typo. It answers for revoked codes as
     * well, on purpose — see that migration for why the state is decided in PHP
     * under the policy rather than filtered away in SQL.
     */
    public static function organizationIdFor(string $code): ?int
    {
        if (blank($code)) {
            return null;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $id = DB::selectOne(
                'SELECT akop_organization_invite_organization_id(?) AS organization_id',
                [$code],
            )?->organization_id;

            return $id === null ? null : (int) $id;
        }

        // SQLite (dev/tests) has no RLS: the global scope is the only barrier.
        return static::withoutGlobalScopes()
            ->where('code', $code)
            ->value('organization_id');
    }

    /**
     * Where a browser goes to join.
     */
    public function joinUrl(): string
    {
        return route('join.create', ['code' => $this->code]);
    }

    /**
     * The same invitation, as a tap on a phone.
     *
     * `wa.me` with prefilled text is what makes "just send us a message" true
     * without opening AKOP Pro's number to every stranger who learns it: the
     * person still sends the message themselves, but it arrives carrying the
     * keyword that entitles it to an answer. See `RecordAssistantEvent` for the
     * rule that buys.
     *
     * Null when the assistant number is unconfigured — the screen says so
     * rather than rendering a link to nowhere.
     */
    /**
     * The live invite behind a code, or null when there is nothing usable.
     *
     * Two steps, and the split is the RLS design: the organization id comes from
     * a SECURITY DEFINER function, because whoever holds the code has no tenant
     * of its own and the table is under a policy; the row itself is then read
     * *inside* that organization like anybody else's. Entered with `runFor()`,
     * so the caller's own tenant — none in the webhook, the sender's when a
     * known number asks to move — is put back on the way out.
     */
    public static function forCode(string $code): ?self
    {
        $organizationId = self::organizationIdFor($code);

        if ($organizationId === null) {
            return null;
        }

        return Tenancy::runFor($organizationId, function () use ($code) {
            $invite = self::with('organization')->where('code', $code)->first();

            return $invite?->isLive() ? $invite : null;
        });
    }

    public function whatsappUrl(): ?string
    {
        $number = config('services.whatsapp.assistant.number');

        if (blank($number)) {
            return null;
        }

        return 'https://wa.me/'.$number.'?text='.rawurlencode(AdvanceWhatsappOnboarding::KEYWORD.' '.$this->code);
    }
}
