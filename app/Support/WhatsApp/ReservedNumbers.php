<?php

namespace App\Support\WhatsApp;

use App\Enums\ReservedNumber;
use App\Models\User;
use App\Models\WhatsappNumber;

/**
 * The numbers that are never anybody's customer.
 *
 * Three lines can reach a salesperson's WhatsApp and look exactly like a lead:
 * AKOP Pro's own assistant, a colleague's paired handset, and another number of
 * the organization itself. Each of them created a customer record — with a name,
 * a pipeline stage and, in the assistant's case, the whole conversation with the
 * bot imported as history.
 *
 * It lives here, and not as a private method on `RecordWhatsAppEvent`, because
 * the same question is asked from two sides that must agree: the webhook, on the
 * way in, and `UpdateCustomerRequest`, where a person can type any number into
 * the field by hand. A guard on only one of them is a guard on neither.
 *
 * **Reads the current tenant.** The seller and organization lookups are scoped
 * by `BelongsToOrganization` (and, for `whatsapp_numbers`, by the RLS policy
 * underneath it), so "a seller" means a seller *on this team*. A number that is
 * somebody's handset in another organization is a legitimate customer here, and
 * answering otherwise would both drop real conversations and leak that the
 * number exists elsewhere.
 */
class ReservedNumbers
{
    public static function includes(?string $phone): bool
    {
        return static::matching($phone) !== null;
    }

    /**
     * Which of the three it is, or null when the number is a real customer's.
     *
     * Two queries in the worst case, and it runs once per inbound message — the
     * caller is a queued job (`ProcessWhatsAppWebhook`), never a request, so
     * that cost buys simplicity: no cache to hold, and nothing to go stale
     * against a long-lived worker that changes tenant between jobs.
     */
    public static function matching(?string $phone): ?ReservedNumber
    {
        $variants = PhoneNumber::variants($phone);

        if (empty($variants)) {
            return null;
        }

        // Config, so it costs nothing and comes first. Unset, it matches
        // nothing — `PhoneNumber::matches()` refuses a blank side, which is the
        // safe direction to fail (see the README).
        if (PhoneNumber::matches($phone, config('services.whatsapp.assistant.number'))) {
            return ReservedNumber::Assistant;
        }

        // `users.whatsapp_number` is written by the pairing, already normalized,
        // so the folded spellings can be compared by the unique index.
        if (User::query()->whereIn('whatsapp_number', $variants)->exists()) {
            return ReservedNumber::SellerHandset;
        }

        // `whatsapp_numbers.display_phone_number` is not: it is stored exactly
        // as Meta writes it ("+55 20 98123-4567"), which is why this one cannot
        // be a `whereIn` and is compared after normalizing instead. The set is
        // one row per salesperson, not per customer.
        $ownNumber = WhatsappNumber::query()
            ->whereNotNull('display_phone_number')
            ->pluck('display_phone_number')
            ->contains(fn (string $number) => PhoneNumber::matches($number, $phone));

        return $ownNumber ? ReservedNumber::OrganizationNumber : null;
    }
}
