<?php

namespace App\Support\Conversation;

use App\Models\Customer;
use App\Models\Interaction;
use App\Services\ConversationInsightService;
use Carbon\CarbonInterface;
use Closure;

/**
 * Goes through what a rolling read has not seen, one chunk at a time, in date
 * order, and can stop and pick up again.
 *
 * **A walk that stops keeps its place in `walk`, not in the coverage mark.**
 * Chunks go in date order while the mark is an id, and imported history makes
 * the two disagree: advancing `covered_through_id` chunk by chunk would mark
 * older-dated, later-arrived rows as read before they were. So the mark moves
 * only when the walk ends, and until then `walk` records the rows the walk took
 * on (`through_id`) and the last one it read.
 */
class ConversationWalk
{
    public const CHUNK_SIZE = 40;

    /**
     * A result still carrying `walk` is unfinished: time ran out at `$until`.
     * Null means there was nothing to read.
     *
     * @param  array<string, mixed>|null  $state  what the last walk left
     * @param  Closure(array<string, mixed>|null, array<int, Interaction>): array<string, mixed>  $read
     * @param  Closure(array<string, mixed>): mixed|null  $save  called after every chunk
     * @return array<string, mixed>|null
     */
    public function run(Customer $customer, ?array $state, Closure $read, ?Closure $save = null, ?CarbonInterface $until = null): ?array
    {
        $result = $state;
        $walk = $result['walk'] ?? null;
        $mark = (int) ($result['covered_through_id'] ?? 0);

        $unread = ConversationInsightService::unread(Interaction::where('customer_id', $customer->getKey())->onTheSellersLine($customer), $result);

        // Fixed at the start so a message landing mid-walk is left for the
        // next read rather than covered by a mark that never saw it.
        $throughId = $walk['through_id'] ?? (clone $unread)->max('id');

        if ($throughId === null) {
            return null;
        }

        $query = $unread
            ->where('id', '<=', $throughId)
            ->when($walk, fn ($query) => $query->whereRowValues(['occurred_at', 'id'], '>', [$walk['occurred_at'], $walk['id']]))
            ->select(['id', 'occurred_at', 'type', 'content', 'metadata'])
            ->orderBy('occurred_at')
            ->orderBy('id');

        $first = true;

        foreach ($query->cursor()->chunk(self::CHUNK_SIZE) as $chunk) {
            // Time is checked before a chunk, not after one: checked after,
            // the last chunk still ended on a yield, and finishing took a
            // continuation of its own — which a budget stop could then cancel,
            // throwing away a read already paid for in full (second roast,
            // 2026-11-12). Before, a walk yields only with work left, and
            // always reads at least one chunk.
            if (! $first && $until?->lessThanOrEqualTo(now())) {
                return $result;
            }

            $first = false;
            $rows = $chunk->all();
            $last = $chunk->last();

            // Kept as a naive "Y-m-d H:i:s" string, matching how `occurred_at`
            // is stored. It only moves forward: a chunk of late history is
            // older than what was already read, and the date the panel prints
            // is still the newest message covered.
            $newest = collect($rows)->max(fn (Interaction $interaction) => $interaction->occurred_at->format('Y-m-d H:i:s'));

            $result = [
                ...$read($result, $rows),
                'covered_until' => max($result['covered_until'] ?? '', $newest),
                'covered_through_id' => $mark,
                'walk' => [
                    'through_id' => $throughId,
                    'occurred_at' => $last->occurred_at->format('Y-m-d H:i:s'),
                    'id' => $last->id,
                ],
            ];

            if ($save) {
                $save($result);
            }
        }

        unset($result['walk']);
        $result['covered_through_id'] = max($mark, (int) $throughId);

        return $result;
    }

    /** One message as a prompt line, saying who wrote it. */
    public static function line(Interaction $interaction): string
    {
        $when = $interaction->occurred_at->format('d/m/Y H:i');
        $type = $interaction->type->label();
        $direction = match (true) {
            $interaction->outbound() => 'vendedor',
            $interaction->inbound() => 'cliente',
            default => 'registro',
        };

        return "- [{$when}] ({$type}, {$direction}) {$interaction->content}";
    }
}
