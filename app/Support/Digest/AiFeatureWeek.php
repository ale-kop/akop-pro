<?php

namespace App\Support\Digest;

use App\Enums\UsageFeature;

/**
 * One AI feature's week: what it is configured to run on, and what it did.
 *
 * **The model is the one configured now, not the one each call used.**
 * `akop_usage_totals()` does not group by model, and giving it the column means
 * dropping and recreating a `SECURITY DEFINER` function. The digest runs on the
 * server whose config it reads, so this is true for every week except the one
 * in which a model changed — and in that week an unpriced count is what would
 * show a model the price table does not know. The e-mail says "configurado".
 */
class AiFeatureWeek
{
    public function __construct(
        public readonly UsageFeature $feature,
        public readonly ?string $model,
        public readonly ?string $effort,
        public readonly int $calls,
        /** Micro-dollars. AI is billed in USD only. */
        public readonly int $costMicros,
        public readonly int $unpriced,
    ) {}
}
