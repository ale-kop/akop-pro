<?php

namespace App\Support\Conversation;

use App\Models\Customer;
use Illuminate\Support\Facades\Cache;

/**
 * One reader of a customer's conversation at a time: the live scan
 * (`RecordPendingRequests`) and the standing-facts backfill
 * (`BackfillStandingFacts`) take the same claim.
 *
 * Both write highlights and resolve them against what the other may be
 * writing that second. Every write is idempotent on its own
 * (`withTrashed()->createOrFirst()`), but a resolution is a judgement made over
 * a list read moments earlier, and two passes each judging over a list the
 * other is changing is how a fact gets resolved by a message that was never
 * shown next to it.
 *
 * Whoever finds it taken steps aside and costs nothing: the live scan leaves
 * its watermark where it was, so the next sweep reads the same messages; the
 * backfill puts its step back on the queue.
 *
 * A lock with a lifetime, not a flag: a worker killed mid-read releases it by
 * expiry. Longer than one model call (60s) and the writes around it.
 */
final class ReadingClaim
{
    public const SECONDS = 180;

    /**
     * Runs `$read` holding the claim.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return array{0: bool, 1: T|null} whether it ran, and what it returned
     */
    public static function run(Customer $customer, callable $read): array
    {
        $lock = Cache::lock("conversation-reading:{$customer->organization_id}:{$customer->getKey()}", self::SECONDS);

        if (! $lock->get()) {
            return [false, null];
        }

        try {
            return [true, $read()];
        } finally {
            $lock->release();
        }
    }
}
