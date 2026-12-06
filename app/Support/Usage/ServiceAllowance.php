<?php

namespace App\Support\Usage;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Meta's monthly allowance of free service messages, per business phone number.
 *
 * The price of a message depends on how many went before it, so the count has
 * to exist at the instant the cost is frozen onto the row. It lives in
 * `whatsapp_service_counters`, one row per number per month, and nowhere in
 * `usage_events`: AKOP Pro's assistant sends every organization's replies from
 * a single number, so its allowance is shared across tenants and a count kept
 * under RLS would hand each organization a fresh one. The migration says the
 * same from the table's side.
 *
 * **Counting and answering are one statement.** A `COUNT(*)` followed by an
 * `INSERT` lets two sends in the same instant both read 999 and both be free;
 * an upsert that returns the new value cannot.
 */
class ServiceAllowance
{
    public static function limit(): int
    {
        return (int) config('akop.usage.whatsapp_free_service_messages');
    }

    /**
     * Counts one more service message through this number and says whether it
     * fell inside the allowance.
     *
     * A message with no number to attribute it to is never free: it cannot be
     * counted, and granting an allowance nobody is keeping would under-report.
     *
     * Call it inside the transaction that writes the usage row, so a row that
     * fails to write takes its count back with it.
     */
    public static function consume(?string $phoneNumberId, CarbonInterface $at): bool
    {
        if ($phoneNumberId === null || $phoneNumberId === '') {
            return false;
        }

        $stamp = $at->format('Y-m-d H:i:s');

        // Raw because Eloquent has no "increment and hand me the result" in one
        // statement, and the result is the whole point. The clock is PHP's —
        // bound — for the reason the Dates section of AGENTS.md gives.
        $row = DB::selectFromWriteConnection(
            'INSERT INTO whatsapp_service_counters (phone_number_id, month, messages, created_at, updated_at)
             VALUES (?, ?, 1, ?, ?)
             ON CONFLICT (phone_number_id, month)
             DO UPDATE SET messages = whatsapp_service_counters.messages + 1, updated_at = EXCLUDED.updated_at
             RETURNING messages',
            [$phoneNumberId, $at->copy()->startOfMonth()->toDateString(), $stamp, $stamp],
        )[0];

        return (int) $row->messages <= static::limit();
    }
}
