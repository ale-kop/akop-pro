<?php

namespace App\Actions\Conversation;

use App\Actions\Agenda\RecordPendingRequests;
use App\Enums\HighlightKind;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Support\Assistant\Moment;
use App\Support\Conversation\ConversationReading;
use Illuminate\Support\Carbon;

/**
 * Writes what stood out in a conversation, from the scan's reading.
 *
 * The fourth thing {@see RecordPendingRequests} concludes
 * from one pass, written by its own action the way the deal is. Everything the
 * model claimed has already been checked against the message
 * (`PendingRequestService::normalizeHighlights()`); what is left here is the
 * part that depends on the database:
 *
 * - **Once per message and kind, ever.** The scan re-reads the tail of the
 *   conversation on every pass, so the same sentence comes back. A row that
 *   exists for that message and kind — including one somebody rejected with
 *   "Não é isso" — means there is nothing to write: a suggestion that was
 *   turned down must not return on the next pass.
 * - **A "Prazo" gets its day from PHP**, through {@see Moment}, never from the
 *   model — the reason `DueDate`'s docblock gives — counted from the day the
 *   message was sent, not the day it was read. A phrase that names no day,
 *   or one that rolled more than a year out, keeps the highlight with no date;
 *   it then lasts its kind's fortnight.
 * - **"Resolved" only touches rows of this customer** that were still open,
 *   and keeps the message that resolved it.
 * - **Two passes can race to the same row** (the sweep and a job retried
 *   under it). `createOrFirst()` takes a savepoint, so the loser finds the
 *   winner's row instead of failing the pass after its entries were written —
 *   or, inside a transaction, aborting it.
 */
class RecordConversationHighlights
{
    /** Further out than this, a quoted day is a roll-forward, not a plan. */
    private const MAX_DUE_DAYS = 365;

    /**
     * @return int how many were written
     */
    public function handle(Customer $customer, ConversationReading $reading): int
    {
        foreach ($reading->resolved as $resolved) {
            ConversationHighlight::query()
                ->where('customer_id', $customer->getKey())
                ->whereKey($resolved['id'])
                ->whereNull('resolved_at')
                ->update([
                    'resolved_at' => now(),
                    'resolved_by_interaction_id' => $resolved['interaction_id'],
                ]);
        }

        $written = 0;

        foreach ($reading->highlights as $highlight) {
            $exists = ConversationHighlight::withTrashed()
                ->where('interaction_id', $highlight['interaction_id'])
                ->where('kind', $highlight['kind'])
                ->exists();

            if ($exists) {
                continue;
            }

            $row = ConversationHighlight::withTrashed()->createOrFirst([
                'interaction_id' => $highlight['interaction_id'],
                'kind' => $highlight['kind'],
            ], [
                'customer_id' => $customer->getKey(),
                'text' => $highlight['text'],
                'quote' => $highlight['quote'],
                'due_on' => $highlight['kind'] === HighlightKind::Timing
                    ? $this->day($highlight['deadline'], $highlight['said_on'] ?? null)
                    : null,
            ]);

            $written += (int) $row->wasRecentlyCreated;
        }

        return $written;
    }

    /**
     * Counted from the day the customer said it: "até sexta" in a message from
     * September is a Friday in September, which then simply goes out of date.
     */
    private function day(?string $phrase, ?Carbon $saidOn): ?string
    {
        if (blank($phrase)) {
            return null;
        }

        $from = $saidOn ?? now();
        [$date] = Moment::parse($phrase, $from);

        return $date && $date->lte($from->copy()->addDays(self::MAX_DUE_DAYS)) ? $date->toDateString() : null;
    }
}
