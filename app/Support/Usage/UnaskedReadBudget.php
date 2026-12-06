<?php

namespace App\Support\Usage;

use App\Enums\UsageFeature;
use App\Models\UsageEvent;

/**
 * The monthly ceiling on conversation reads no new message asked for: the
 * hourly sweep (`assistant:sweep-conversation-reads`) and the weekly rebuild
 * (`assistant:rebuild-conversation-reads`). One budget for both, so the
 * rebuild cannot spend what the owner set aside for the sweep twice
 * (`akop.usage.conversation_sweep_ceiling_usd`).
 *
 * Read inside a tenant: `usage_events` is under RLS, so the spend is the
 * entered organization's.
 */
class UnaskedReadBudget
{
    /**
     * This month's real spend on reads, in the only currency they are billed
     * in. An experiment's calls are excluded: nobody's customers asked for
     * those.
     */
    public static function spentThisMonth(): int
    {
        return (int) UsageEvent::query()
            ->where('feature', UsageFeature::ConversationInsight->value)
            ->where('currency', 'USD')
            ->whereNull('experiment')
            ->where('occurred_at', '>=', now()->startOfMonth())
            ->sum('cost_micros');
    }

    public static function ceiling(): int
    {
        return (int) round(config('akop.usage.conversation_sweep_ceiling_usd') * 1_000_000);
    }

    public static function reached(): bool
    {
        return static::spentThisMonth() >= static::ceiling();
    }
}
