<?php

namespace App\Enums;

/**
 * How Meta prices an outbound WhatsApp message.
 *
 * Since 2025-07-01 the bill is **per delivered message**, not per 24h
 * conversation, and the rate is decided by two things: the recipient's country
 * and this category. The country is fixed here — the product is Brazil-only —
 * so the category is the whole of the rate key.
 *
 * `Authentication` is deliberately absent. AKOP Pro sends no one-time-password
 * templates and has no reason to; leaving it out means a send that somehow
 * became one lands *unpriced* and visible in the report, instead of being
 * priced by a number nobody checked.
 *
 * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing
 */
enum WhatsAppCategory: string
{
    /** A template that promotes something. Nothing in this app sends one today. */
    case Marketing = 'marketing';

    /** A transactional template — every notice the assistant sends is one. */
    case Utility = 'utility';

    /**
     * Free-form text inside the 24h customer service window.
     *
     * Free since 2024-11-01 and **billed again from 2026-10-01**, at the same
     * rate as utility/authentication in each market — see
     * `App\Support\Usage\WhatsAppPricing::SERVICE_MESSAGES_BILLED_FROM` for
     * what holds that date to a real number rather than to somebody's memory.
     */
    case Service = 'service';

    public function label(): string
    {
        return match ($this) {
            self::Marketing => 'Marketing',
            self::Utility => 'Utilidade',
            self::Service => 'Atendimento',
        };
    }
}
