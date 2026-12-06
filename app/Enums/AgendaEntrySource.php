<?php

namespace App\Enums;

/**
 * Who put an agenda entry here.
 *
 * The same vocabulary `Interaction::SOURCE_MANUAL` / `SOURCE_ASSISTANT` already
 * uses, plus the one this feature adds: `Auto`, an entry nobody asked for —
 * `ScanPendingRequests` read a conversation and concluded the customer is
 * waiting on something.
 *
 * It is not derivable from `created_by`. That column is null for an automatic
 * entry *and* for one whose author was force-deleted, and a salesperson has to
 * be able to tell what they wrote from what a model inferred: deleting an
 * automatic entry is how somebody disagrees with it, and disagreeing with your
 * own note makes no sense.
 */
enum AgendaEntrySource: string
{
    /** Typed on the customer screen. */
    case Manual = 'manual';

    /** Dictated or typed to the WhatsApp assistant. */
    case Assistant = 'assistant';

    /** Inferred from a conversation by `ScanPendingRequests`. */
    case Auto = 'auto';

    /**
     * Whether the entry should say out loud where it came from.
     *
     * Only the automatic one does. A salesperson knows what they wrote, and a
     * badge on every row would be noise that buries the one row that needs it.
     */
    public function announced(): bool
    {
        return $this === self::Auto;
    }

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Criada por você',
            self::Assistant => 'Criada pelo assistente',
            self::Auto => 'Sugerida pelo assistente',
        };
    }
}
