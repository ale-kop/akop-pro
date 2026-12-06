<?php

namespace App\Support\Superadmin;

use App\Enums\SupportAction;
use App\Models\Organization;
use App\Models\SuperadminAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

/**
 * Support mode: an AKOP Pro agent working inside a customer's organization.
 *
 * **The agent stays themselves.** This is not impersonation — nobody is signed
 * in as a customer's salesperson. What changes is only which organization the
 * request is for, so anything written during support carries the support
 * agent's own `user_id`. The alternative would forge the customer's record: a
 * task opened while helping somebody would show in their history as having
 * been opened by their own salesperson.
 *
 * Three things make the session safe to hand out, and each is enforced on
 * **every request**, never only at the door:
 *
 * - `organizationId()` re-checks the `superadmin` gate. A role revoked with
 *   `akop:superadmin --revoke` ends the session on the next click, without
 *   anybody having to find and destroy it.
 * - It expires, on a **fixed** time-box that activity does not extend. The
 *   point is that a session cannot be kept open by working in it; a support
 *   visit is a visit.
 * - Writing is off until it is switched on, separately and audibly. Most
 *   support is looking, and a log that cannot distinguish looking from changing
 *   says very little.
 *
 * Every session key lives here, because they are read in a middleware, a
 * controller and a Blade banner — three places that must agree, and would
 * eventually not.
 */
class SupportSession
{
    /**
     * How long a visit lasts. Not extended by activity: see the class docblock.
     */
    public const MINUTES = 30;

    private const ORGANIZATION = 'support.organization_id';

    private const NAME = 'support.organization_name';

    private const EXPIRES = 'support.expires_at';

    private const WRITES = 'support.writes';

    private const VISIT = 'support.visit_id';

    public static function start(Organization|int $organization, string $name): void
    {
        Session::put(self::ORGANIZATION, $organization instanceof Organization ? $organization->id : $organization);
        Session::put(self::NAME, $name);
        Session::put(self::EXPIRES, now()->addMinutes(self::MINUTES)->toDateTimeString());

        // A visit has a beginning, a password behind it and an end, so it gets
        // an identity — the log is read one visit at a time, and inferring the
        // boundaries from the clock is wrong exactly when two agents are inside
        // the same organization at once.
        Session::put(self::VISIT, (string) Str::uuid());

        // Never inherited from a previous visit.
        Session::forget(self::WRITES);
    }

    public static function stop(): void
    {
        Session::forget([self::ORGANIZATION, self::NAME, self::EXPIRES, self::WRITES, self::VISIT]);
    }

    public static function allowWrites(): void
    {
        Session::put(self::WRITES, true);
    }

    /**
     * The organization being supported, or null — which is also the answer when
     * the visit has expired or the role has been revoked since it began.
     */
    public static function organizationId(): ?int
    {
        // `has()` and not `isStarted()`: the store exists outside a request
        // too — in a job, in a command — and answers false there, which is the
        // right answer. `isStarted()` would additionally be false immediately
        // *after* a request, making the visit look ended to anything reading it
        // between two requests.
        if (! Session::has(self::ORGANIZATION)) {
            return null;
        }

        // Re-checked here rather than trusted from the door: `can()` is the
        // gate, which reads the flag *and* the e-mail domain, so a support role
        // that stops being valid stops working mid-session.
        if (! auth()->user()?->can('superadmin')) {
            static::stop();

            return null;
        }

        if (now()->greaterThan(static::expiresAt())) {
            static::stop();

            return null;
        }

        return (int) Session::get(self::ORGANIZATION);
    }

    public static function isActive(): bool
    {
        return static::organizationId() !== null;
    }

    public static function organizationName(): ?string
    {
        return static::isActive() ? Session::get(self::NAME) : null;
    }

    public static function expiresAt(): ?Carbon
    {
        $expiresAt = Session::get(self::EXPIRES);

        return $expiresAt ? Carbon::parse($expiresAt) : null;
    }

    public static function allowsWrites(): bool
    {
        return static::isActive() && Session::get(self::WRITES) === true;
    }

    /**
     * Writes one line of the record.
     *
     * The actor's e-mail and the organization's name are copied in as text
     * beside the ids on purpose — see the migration. The payload is reduced to
     * its **keys** before it gets here and never carries a value.
     *
     * @param  array<string, mixed>|null  $extra
     */
    public static function record(SupportAction $action, ?Request $request = null, ?array $extra = null): void
    {
        $user = auth()->user();

        if (! $user) {
            return;
        }

        SuperadminAuditLog::create([
            'user_id' => $user->id,
            'actor_email' => $user->email,
            'organization_id' => Session::get(self::ORGANIZATION),
            'organization_name' => Session::get(self::NAME, '—'),
            'visit_id' => Session::get(self::VISIT),
            'action' => $action,
            'method' => $request?->method(),
            'path' => $request?->path(),
            'route_name' => $request?->route()?->getName(),
            'ip' => $request?->ip(),
            'user_agent' => str($request?->userAgent() ?? '')->limit(255)->value() ?: null,
            ...($extra ?? []),
        ]);
    }
}
