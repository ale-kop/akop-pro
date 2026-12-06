<?php

namespace App\Support\Digest;

/**
 * One week of the conversation scan under one model and effort.
 *
 * **Only the highlights ratio is a paraphrase signal.** A highlight is kept
 * only when its quote is in the message word for word
 * (`ConversationHighlight::quotes()`); tasks and promises are dropped by
 * direction checks and also lose items to the per-list cap of 3, so a low ratio
 * there says nothing about how faithfully the model quotes. The other two are
 * printed, never judged.
 */
class ScanTally
{
    /**
     * Below this many highlights proposed, the ratio is printed and not judged:
     * at soft-launch volume one bad scan would move it by tens of points.
     */
    public const MIN_HIGHLIGHTS = 20;

    /** Kept/proposed below this, with enough to judge, marks the week. */
    public const MIN_KEPT_RATIO = 0.7;

    public function __construct(
        public readonly string $model,
        public readonly ?string $effort,
        public readonly int $scans,
        public readonly int $customerScans,
        /** @var array<string, int> keyed by list */
        public readonly array $proposed,
        /** @var array<string, int> keyed by list */
        public readonly array $kept,
    ) {}

    /** Kept over proposed for one list, or null when nothing was proposed. */
    public function ratio(string $list): ?float
    {
        $proposed = $this->proposed[$list] ?? 0;

        return $proposed > 0 ? ($this->kept[$list] ?? 0) / $proposed : null;
    }

    public function enoughToJudge(): bool
    {
        return ($this->proposed['highlights'] ?? 0) >= self::MIN_HIGHLIGHTS;
    }

    /**
     * The model is paraphrasing enough that highlights are being lost.
     */
    public function losesQuotes(): bool
    {
        return $this->enoughToJudge() && $this->ratio('highlights') < self::MIN_KEPT_RATIO;
    }

    /** Whether this is the setting the scan runs on now. */
    public function isConfigured(?string $model, ?string $effort): bool
    {
        return $this->model === $model && $this->effort === (blank($effort) ? null : $effort);
    }
}
