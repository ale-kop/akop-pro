<?php

namespace App\Support\Customers;

use App\Enums\InteractionType;
use App\Enums\RecommendationVerdict;
use App\Services\Customers\RecommendationService;

/**
 * One decided answer to "what do I do about this customer now?".
 *
 * Every field except the verdict is nullable, and none of them is filled in to
 * make the object look complete. A `wait` carries no opening line because there
 * is nothing to open; a `not_enough` carries no channel because naming one
 * would be advice. What the shape refuses to express is a recommendation that
 * says something without saying what to do — the failure this whole feature
 * exists to avoid.
 *
 * It is a value, not a record: nothing stores it. A recommendation is a
 * function of the customer's state at the moment it was asked for, and a stored
 * one is right once and quietly wrong afterwards — which is exactly what the
 * briefing's `next_action` became. {@see RecommendationService}
 * caches it against a fingerprint of that state instead, so it survives only as
 * long as the facts under it do.
 */
final class Recommendation
{
    public function __construct(
        public readonly RecommendationVerdict $verdict,
        /** One line: what in the record led here. */
        public readonly ?string $because = null,
        /** The interaction that line is about, when it is about one. */
        public readonly ?int $interactionId = null,
        /** How to reach out — only ever set on an actionable verdict. */
        public readonly ?InteractionType $channel = null,
        /** The first line to send, in this customer's register. Copy-pasteable. */
        public readonly ?string $opening = null,
        /** What to put in front of them, drawn from what the organization sells. */
        public readonly ?string $offer = null,
        /** What not to do or say with this person. */
        public readonly ?string $avoid = null,
        /** What is being waited on, in the words somebody actually used. */
        public readonly ?string $until = null,
        /** The same advice as one line on the agenda, when it is worth writing down. */
        public readonly ?string $task = null,
    ) {}

    public static function notEnough(string $because): self
    {
        return new self(RecommendationVerdict::NotEnough, $because);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'verdict' => $this->verdict->value,
            'because' => $this->because,
            'interaction_id' => $this->interactionId,
            'channel' => $this->channel?->value,
            'opening' => $this->opening,
            'offer' => $this->offer,
            'avoid' => $this->avoid,
            'until' => $this->until,
            'task' => $this->task,
        ];
    }

    /**
     * Reads one back out of the cache.
     *
     * Forgiving in the same way `Draft::fromArray()` is, and for the same
     * reason: what comes back was written by an older deploy of this class, and
     * an entry that no longer reads is cheaper to recompute than to throw over.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $verdict = RecommendationVerdict::tryFrom((string) ($data['verdict'] ?? ''));

        if (! $verdict) {
            return null;
        }

        return new self(
            verdict: $verdict,
            because: $data['because'] ?? null,
            interactionId: $data['interaction_id'] ?? null,
            channel: InteractionType::tryFrom((string) ($data['channel'] ?? '')),
            opening: $data['opening'] ?? null,
            offer: $data['offer'] ?? null,
            avoid: $data['avoid'] ?? null,
            until: $data['until'] ?? null,
            task: $data['task'] ?? null,
        );
    }
}
