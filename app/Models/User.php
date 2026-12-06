<?php

namespace App\Models;

// Uncomment to enforce email verification (e.g., for 2-step login flow):
// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Enums\UserRole;
use App\Mail\PasswordResetLink;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\HasAvatar;
use App\Support\Superadmin\SupportSession;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;

class User extends Authenticatable implements HasMedia
{
    /** @use HasFactory<UserFactory> */
    use BelongsToOrganization, HasAvatar, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'organization_id', 'role', 'name', 'email', 'password', 'preferences',
        'whatsapp_number', 'whatsapp_verified_at', 'whatsapp_notices',
        'whatsapp_pairing_code', 'whatsapp_pairing_expires_at',
        'whatsapp_two_factor',
    ];

    protected $hidden = ['password', 'remember_token'];

    /**
     * Not decoration: `is_superadmin` is absent from `$fillable`, so a model
     * that was just created does not carry the column until it is read back —
     * and `isSuperadmin()` reading an attribute that is not there throws
     * `MissingAttributeException` under `Model::shouldBeStrict()`, which is on
     * everywhere except production. Production would answer `null`, deny, and
     * say nothing. The default states what the column means instead of leaving
     * the two environments to disagree.
     */
    protected $attributes = [
        'is_superadmin' => false,
        // The same reasoning, for the handset: a model just created without a
        // number does not carry these columns until read back, and the screens
        // that name the line a person can connect read them off the signed-in
        // user (`ConnectCard`, `WhatsappSetup`). An account with no handset is
        // a real state, so the default says so instead of strict mode throwing
        // on it. The pairing code, likewise: no code outstanding.
        'whatsapp_number' => null,
        'whatsapp_verified_at' => null,
        'whatsapp_pairing_code' => null,
        'whatsapp_pairing_expires_at' => null,
    ];

    /**
     * A colleague thread carries a copy of the colleague's name (README,
     * "Colleague conversations"): read live, every list, the calendar and the
     * digest would need the relation eager-loaded, and one missed would be a
     * lazy load strict mode does not catch on a single row. This is the copy's
     * one writer. Inside the user's organization whatever the caller stands
     * in, since `customers` is under RLS and a rename can happen with no
     * request behind it.
     */
    protected static function booted(): void
    {
        static::updated(function (self $user) {
            if (! $user->wasChanged('name') || ! $user->organization_id) {
                return;
            }

            Tenancy::runFor($user->organization_id, fn () => Customer::withoutGlobalScope(Customer::THREADS_SCOPE)
                ->where('colleague_user_id', $user->id)
                ->update(['name' => $user->name]));
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
            'role' => UserRole::class,
            'whatsapp_verified_at' => 'datetime',
            'whatsapp_setup_offered_at' => 'datetime',
            'whatsapp_notices' => 'boolean',
            'is_superadmin' => 'boolean',
            'whatsapp_pairing_expires_at' => 'datetime',
            'whatsapp_two_factor' => 'boolean',
            'whatsapp_login_expires_at' => 'datetime',
            'whatsapp_login_confirmed_at' => 'datetime',
            'email_confirmation_expires_at' => 'datetime',
        ];
    }

    /**
     * Normalizes on write, everywhere a value reaches this column — direct
     * `create()`/`update()` calls, `forceFill()` (see `RemoveMember`,
     * `VerifyEmailAddress`), console commands, all of it.
     *
     * The column's unique index is a plain btree with no knowledge of case, so
     * `Ana@empresa.example` and `ana@empresa.example` were two rows to Postgres.
     * WhatsApp onboarding and the console commands already lowercased by hand
     * before writing here — this makes that the column's own rule instead of
     * something every caller has to remember, and matches the `LOWER(email)`
     * unique index added alongside it (see the migration).
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => $value === null ? null : Str::lower(trim($value)),
        );
    }

    /**
     * The one timestamp here that keeps its microseconds, written by
     * `RevokeSessions` and read by `EndRevokedSessions`.
     *
     * A `datetime` cast would format it through the grammar's `Y-m-d H:i:s`
     * before it reached the column, so a session signed in a fraction of a
     * second before a revocation would compare equal to it and survive. Absent
     * from `$fillable` for the reason `is_superadmin` is: no `update()` should
     * be able to move it backwards and revive what it ended.
     */
    protected function sessionsRevokedAt(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : Date::parse($value),
            set: fn (?CarbonInterface $value) => $value?->format('Y-m-d H:i:s.u'),
        );
    }

    public function preference(string $key, mixed $default = null): mixed
    {
        return data_get($this->preferences, $key, $default);
    }

    /**
     * Sends the recovery link as one of our own mails rather than Laravel's.
     *
     * `Illuminate\Auth\Notifications\ResetPassword` is the only message the
     * app never wrote, so it was the only one that arrived in English — on the
     * one screen where somebody is already unsure about their account. See
     * `PasswordResetLink` for why translating the framework's strings was not
     * enough.
     *
     * The URL is built here and not in the Mailable: the worker that renders it
     * has no request, matching what `SendPasswordSetupLink` already does.
     *
     * Nothing goes to an address nobody verified — a recovery link there is the
     * account handed to whoever typed it. `ForgotPasswordController` already
     * finds only verified addresses; this is the same rule at the send.
     */
    public function sendPasswordResetNotification($token): void
    {
        if (! $address = $this->mailableAddress()) {
            return;
        }

        Mail::to($this->mailableAddress())->queue(new PasswordResetLink(
            user: $this,
            url: route('password.reset', ['token' => $token, 'email' => $address]),
            expiresInMinutes: (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
        ));
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'assigned_to');
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }

    /**
     * Deals this user owns — independent from `customers()`: a deal's
     * `user_id` may differ from the customer's own `assigned_to`.
     */
    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    /**
     * WhatsApp numbers where the user talks
     */
    public function whatsappNumbers(): HasMany
    {
        return $this->hasMany(WhatsappNumber::class);
    }

    /**
     * Whether AKOP Pro can tell this person a message of theirs was not
     * delivered. The notice comes from Meta's delivery receipts
     * (`RecordWhatsAppEvent` → `NotifyFailedMessage`), which only a line on the
     * Cloud API has; the direct connection reads without receipts. So the promise is made
     * only to somebody holding a Coexistence line.
     */
    public function receivesDeliveryNotices(): bool
    {
        return $this->whatsappNumbers()->exists();
    }

    public function scopeAdmins(Builder $query): void
    {
        $query->where('role', UserRole::Admin);
    }

    /**
     * Sellers who have proved they hold the handset behind `whatsapp_number`.
     *
     * The column alone is not enough to message someone: it is filled by the
     * pairing message itself, so an unverified row should never exist — the
     * scope states the invariant rather than trusting it.
     */
    public function scopeWhatsappVerified(Builder $query): void
    {
        $query->whereNotNull('whatsapp_number')->whereNotNull('whatsapp_verified_at');
    }

    public function hasVerifiedWhatsapp(): bool
    {
        return filled($this->whatsapp_number) && ! is_null($this->whatsapp_verified_at);
    }

    /**
     * Whether AKOP Pro may send this person a proactive notice.
     *
     * Two separate facts, deliberately: a verified number says we *can* reach
     * them, the opt-in says we *may*. Unpairing clears the first; "PARAR" clears
     * only the second, so opting back in does not mean pairing again.
     */
    public function wantsWhatsappNotices(): bool
    {
        return $this->hasVerifiedWhatsapp() && $this->whatsapp_notices;
    }

    /**
     * Whether signing in on the web has to be answered on this person's
     * WhatsApp.
     *
     * Two facts, and the pairing half is not decoration. A second factor that
     * outlived the handset able to answer it would be a lockout with no way
     * out but support — so unpairing turns this off in effect, and the account
     * falls back to the password alone rather than becoming unreachable.
     *
     * That is not a way around the factor: unpairing is done from the profile,
     * which is behind a session, which is behind this check.
     *
     * The columns holding a live challenge are absent from `$fillable`
     * deliberately, like `is_superadmin` — they are written by
     * `ChallengeWhatsappLogin` and by nothing else, so no `update()` anywhere
     * can mark a challenge confirmed.
     */
    public function wantsWhatsappTwoFactor(): bool
    {
        return $this->whatsapp_two_factor && $this->hasVerifiedWhatsapp();
    }

    /**
     * Resolves a seller from the number a webhook message came from.
     *
     * Runs with no tenant — that is the whole point, and it is only possible
     * because `users` is deliberately outside RLS (see the README, "Why `users`
     * is left out").
     *
     * The unique index on `whatsapp_number` is not on its own what makes the
     * answer unambiguous: it compares the stored string, so one line paired
     * under both of its Brazilian spellings is two rows it never objected to,
     * in two different organizations. `PairSellerNumber` releases every variant
     * on the way in, which stops another pair forming; `oldest('id')` decides
     * the ones already there, so a seller's commands keep reaching the same
     * organization instead of following the query plan.
     *
     * `withoutGlobalScope('organization')` by name, never `withoutGlobalScopes()`:
     * the plural form would also drop `SoftDeletingScope`, and a member removed
     * from the team would keep answering commands forever.
     */
    public static function forWhatsappNumber(string $whatsappNumber): ?self
    {
        if (blank($whatsappNumber)) {
            return null;
        }

        return static::withoutGlobalScope('organization')
            ->whatsappVerified()
            ->whereIn('whatsapp_number', PhoneNumber::variants($whatsappNumber))
            ->oldest('id')
            ->first();
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /**
     * AKOP Pro's own support role — nothing to do with `role`, which describes
     * a position inside a customer's organization.
     *
     * **Two conditions, and the order is not decorative.** The flag is the
     * identity: it is written by `php artisan akop:superadmin` and by nothing
     * else, which is why it is absent from `$fillable`. The domain is a second
     * condition on top, never the first one — an e-mail here is self-editable
     * and unverified (`ProfileUpdateRequest`, and `MustVerifyEmail` commented
     * out at the top of this file), so a role derived from `@akop.pro` would be
     * granted by renaming yourself. Reversed, this method would be the
     * escalation it exists to prevent.
     *
     * With `akop.superadmin_domains` empty, nobody passes — the safe direction.
     */
    public function isSuperadmin(): bool
    {
        if (! $this->is_superadmin) {
            return false;
        }

        $domains = array_map(
            fn (string $domain) => '@'.ltrim(Str::lower($domain), '@'),
            config('akop.superadmin_domains', []),
        );

        return filled($domains) && Str::endsWith(Str::lower((string) $this->email), $domains);
    }

    /**
     * Whether this person is acting for a given organization **right now**.
     *
     * Every policy in the app asks this, and until support mode existed the
     * answer was simply `organization_id`. It is one method rather than a
     * condition repeated in seven policies because that is what keeps the two
     * halves from drifting: a policy that forgot the second half would refuse
     * support silently, and one that reversed them would grant a superadmin
     * every organization at once — which is exactly the `Gate::before` this
     * codebase refuses to write.
     *
     * The support half is *not* "is a superadmin". It is "has entered this
     * organization", through a visit that is password-confirmed, time-boxed and
     * logged. A superadmin who has entered nothing has no more reach than
     * anybody else.
     */
    public function actsFor(?int $organizationId): bool
    {
        if ($organizationId === null) {
            return false;
        }

        return $this->organization_id === $organizationId
            || SupportSession::organizationId() === $organizationId;
    }

    /**
     * Whether this person has set a password of their own.
     *
     * An invited member is created without one, and the absence *is* the pending
     * state — there is no separate column. It is also what stops them from
     * signing in before accepting: `EloquentUserProvider::validateCredentials()`
     * refuses a null stored hash.
     */
    /**
     * Whether the account has a password at all — the same column as
     * `hasAcceptedInvitation()`, asked for a different reason. An account that
     * signs in from its handset may never have one, and the hardened mode
     * (password *and* handset) needs it.
     */
    public function hasPassword(): bool
    {
        return filled($this->password);
    }

    /**
     * Whether the account can be signed into without its handset: a password,
     * or a confirmed address a recovery link can reach.
     *
     * Unpairing takes the handset away, and for an account with neither of
     * these it is the only way in — what is left is a login nobody can finish.
     */
    public function hasWayInWithoutHandset(): bool
    {
        return $this->hasPassword() || $this->mailableAddress() !== null;
    }

    public function hasAcceptedInvitation(): bool
    {
        return ! is_null($this->password);
    }

    /**
     * The address mail to this person may go to, or null when there is none
     * worth sending to.
     *
     * Verified only. With the handset as identity, an address is something
     * anybody holding the phone can type, and a recovery link mailed to one
     * nobody proved would hand the account to whoever typed it. So every send
     * to a user goes through here — `MailRecipientContractTest` refuses one that
     * does not — except the few that must reach an unproven inbox by design,
     * listed with their reasons in that test.
     */
    public function mailableAddress(): ?string
    {
        return $this->email_verified_at !== null && filled($this->email)
            ? $this->email
            : null;
    }

    /**
     * What names the account where a screen shows "who is signed in": the
     * address when there is one, the handset otherwise.
     */
    public function accountLabel(): string
    {
        return $this->email ?? PhoneNumber::display($this->whatsapp_number);
    }
}
