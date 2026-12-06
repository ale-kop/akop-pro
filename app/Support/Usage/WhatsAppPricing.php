<?php

namespace App\Support\Usage;

use App\Enums\WhatsAppCategory;
use Illuminate\Support\Carbon;

/**
 * Turns one delivered WhatsApp message into money.
 *
 * The same rules as `AiPricing`: integer micro-units, frozen at write time, null
 * when the category has no price here — because
 * "we do not know what this cost" and "this was free" are different facts and
 * a report that merged them would under-report the bill in silence.
 *
 * **The currency is reais, not dollars.** Meta invoices a Brazilian WABA in BRL,
 * so the table is written in it and every row says which currency its figure is
 * in. Nothing here converts: an exchange rate would be a number nobody chose in
 * every report, and it would restate history when it moved.
 *
 * The arithmetic is simpler than the AI half because Meta charges a flat rate
 * per delivered message: there is nothing to multiply, only a rate to look up.
 *
 * **What this measures is what left through AKOP Pro — not an organization's
 * WhatsApp bill.** Under Coexistence, most of a salesperson's traffic is typed
 * in the native WhatsApp Business app; those sends never touch the Cloud API's
 * send endpoint, are not billed by Meta, and are only mirrored to us as
 * `smb_message_echoes`. Counting them here would invent a cost that nobody
 * pays.
 */
class WhatsAppPricing
{
    /**
     * The day free-form replies stop being free.
     *
     * Verbatim from Meta: *"Effective October 1, 2026, Meta will charge for
     * service messages, which have not been charged since November 2024… Rate:
     * By market, rates for service messages are the same as the rates for
     * utility and authentication messages."*
     *
     * It is a constant rather than a comment because a test asserts the price
     * table stops saying zero once this date passes. A date that only lives in
     * prose is a date somebody has to remember, and the failure mode — every
     * assistant reply and every message to a customer silently priced at zero
     * from October onwards — looks exactly like a quiet month.
     *
     * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/non-template-messages
     */
    public const SERVICE_MESSAGES_BILLED_FROM = '2026-10-01';

    /**
     * How long until a free-form reply starts costing money — negative once it
     * already does, and **null when there is nothing left to say** because the
     * table has been updated and the price is no longer zero.
     *
     * The date is the one thing about this change that cannot be automated. The
     * price itself must not be written ahead of time — a rate that is not being
     * charged yet would overstate every report between now and then, which is
     * why `service` was `0.0000` until the day it was charged — and it must not be
     * *derived* from `utility` either, however exactly Meta's wording invites
     * it: `RepriceUsageEvents` re-derives a past row from the current table, so
     * a rule that reads the clock instead of the row would silently restate
     * September at October's price. That is the failure `price_version` exists
     * to prevent.
     *
     * What is left is making sure a person is standing there on the day, which
     * is what the weekly digest uses this for. `UsagePricesTest` is the backstop
     * and fires only *after* the fact; this fires before, three Mondays running.
     */
    public static function serviceRepricingDays(): ?int
    {
        if (static::costMicros(WhatsAppCategory::Service) !== 0) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays(
            Carbon::parse(static::SERVICE_MESSAGES_BILLED_FROM)->startOfDay(),
            false,
        );
    }

    /**
     * The currency {@see costMicros()} is in.
     */
    public static function currency(): string
    {
        return (string) config('akop.usage.whatsapp_currency');
    }

    /**
     * Cost in micro-reais, or null when the category has no published price
     * here.
     *
     * `$withinAllowance` is for a service message that Meta does not charge
     * for — see {@see ServiceAllowance}. It is zero and not null: free is a
     * fact, and a different one from "we have no price".
     */
    public static function costMicros(WhatsAppCategory $category, bool $withinAllowance = false): ?int
    {
        if ($withinAllowance) {
            return 0;
        }

        $prices = (array) config('akop.usage.whatsapp_prices');

        if (! array_key_exists($category->value, $prices)) {
            return null;
        }

        // The float lives here and nowhere else, same as in AiPricing: config
        // is written in dollars so it diffs by eye against Meta's rate card,
        // and becomes an integer before anything is stored.
        return (int) round($prices[$category->value] * 1_000_000);
    }

    /**
     * The measurement, kept whether or not it could be priced.
     *
     * The category is stored even though `feature` already implies it today:
     * the row has to stay readable at the rate it was actually priced at, and
     * a mapping that changes later would otherwise silently restate history —
     * the same reasoning behind `price_version`.
     *
     * @return array<string, int|string|bool|null>
     */
    public static function units(WhatsAppCategory $category, ?string $phoneNumberId = null, bool $withinAllowance = false): array
    {
        return [
            'messages' => 1,
            'category' => $category->value,
            'phone_number_id' => $phoneNumberId,
            'within_allowance' => $withinAllowance,
        ];
    }
}
