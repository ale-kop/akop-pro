<?php

namespace App\Support\Usage;

use App\Enums\UsageFeature;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\Facades\Context;

/**
 * Names the feature an AI call or a send belongs to, and the person it
 * belongs to, for the duration of that call.
 *
 * `laravel/ai`'s `AgentPrompted` carries the model, the tokens and an
 * invocation id — everything except *why* the call was made, which is the one
 * thing a per-feature cost report is about. This is how the answer reaches the
 * listener without threading an argument through the package.
 *
 * **Scoped, with the previous value restored in a `finally`.** The alternative
 * — setting the context and moving on — leaks: a queue worker is long-lived,
 * and the next job on it would attribute its calls to whatever the last one
 * was measuring. Same failure and same shape as the tenant leak that
 * `Tenancy::forget()` exists to prevent, and just as silent: the money would
 * land on a real feature, only the wrong one.
 *
 * ## Whose cost it is
 *
 * `auth()->id()` is null for anything a queue runs, including a reading
 * somebody clicked (docs-and-specs/billing.md, "Per-seller attribution"), and
 * `usage_events.user_id` cannot be backfilled, so it is decided at write time,
 * in this order:
 *
 * 1. **Whoever asked.** {@see by()} names them where a job knows it (the
 *    assistant's seller), and an authenticated request is carried into every
 *    job it dispatches ({@see carryIntoJobs()}), so a reading clicked on the
 *    customer page is the clicker's in the worker too.
 * 2. **Otherwise, whose work it is.** The `owner` given to {@see as()}: the
 *    customer's seller for a reading of that customer, the seller a notice is
 *    sent to, the line's owner for a message on that line. Only used when
 *    nobody asked, so an administrator who opens a seller's customer pays for
 *    what they opened.
 * 3. Otherwise nobody, which the column allows: the cost still lands on the
 *    organization.
 */
class Measured
{
    public const CONTEXT_KEY = 'usage_feature';

    public const USER_KEY = 'usage_user';

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  ?int  $owner  whose work this is, used only when nobody asked
     * @return TReturn
     */
    public static function as(UsageFeature $feature, callable $callback, ?int $owner = null): mixed
    {
        return self::scoped(self::CONTEXT_KEY, $feature->value, fn () => self::user() === null && $owner !== null
            ? self::scoped(self::USER_KEY, $owner, $callback)
            : $callback());
    }

    /**
     * Names the person who asked for what runs inside, over anybody named
     * further out.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function by(?int $userId, callable $callback): mixed
    {
        return $userId === null ? $callback() : self::scoped(self::USER_KEY, $userId, $callback);
    }

    public static function current(): ?UsageFeature
    {
        return UsageFeature::tryFrom((string) Context::get(self::CONTEXT_KEY));
    }

    /**
     * The person a usage row is written for, or null.
     */
    public static function user(): ?int
    {
        $named = Context::get(self::USER_KEY);

        return $named !== null ? (int) $named : auth()->id();
    }

    /**
     * Puts the signed-in person into the payload of every job dispatched while
     * they are signed in, unless a scope already named somebody.
     *
     * At dehydration, not on each request, so it costs nothing on a request
     * that queues nothing, and no middleware can be left off a route group.
     * The worker hydrates the payload before the job runs and forgets it after
     * (the Context repository is scoped), so it cannot reach the next job.
     */
    public static function carryIntoJobs(): void
    {
        Context::dehydrating(function (Repository $context) {
            if (! $context->has(self::USER_KEY) && $id = auth()->id()) {
                $context->add(self::USER_KEY, $id);
            }
        });
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private static function scoped(string $key, mixed $value, callable $callback): mixed
    {
        $previous = Context::get($key);

        Context::add($key, $value);

        try {
            return $callback();
        } finally {
            $previous === null
                ? Context::forget($key)
                : Context::add($key, $previous);
        }
    }
}
