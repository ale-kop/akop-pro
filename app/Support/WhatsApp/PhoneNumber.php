<?php

namespace App\Support\WhatsApp;

/**
 * The one shape a WhatsApp number is stored and compared in.
 *
 * The Cloud API wants E.164 with no "+" and no separators, and that is also
 * what Meta sends back in `from` / `wa_id`. Everything the app persists —
 * `customers.whatsapp_number`, `users.whatsapp_number` — is in this form, so a
 * lookup finds the row a webhook just created.
 *
 * It lives here rather than as a private method on each action because the two
 * sides have to agree: a number written by one normalizer and read by a
 * slightly different one produces a duplicate customer, or a salesperson whose
 * commands stop being recognized. Same reason `MessageStatus::rank()` is an
 * enum instead of a comparison at each site.
 */
class PhoneNumber
{
    public static function normalize(?string $number): string
    {
        return ltrim(preg_replace('/\D/', '', (string) $number), '0');
    }

    /**
     * Whether two numbers are the same line, tolerating Brazil's ninth digit.
     *
     * `normalize()` alone is not enough to *compare* two numbers, only to store
     * one. Meta's `wa_id` is not reliably the number a person would dial: the
     * same Brazilian mobile comes back as `5520981234567` in one payload and
     * `552081234567` in another, and string equality calls those two different
     * people. `PairSellerNumber` sidesteps this by having the salesperson send
     * a code instead of matching a number — a comparison cannot sidestep it.
     *
     * The failure this exists to prevent is the quiet kind: a guard written
     * with `===` looks correct, passes a test written with the same spelling
     * the developer typed, and then does nothing at all against the spelling
     * Meta happens to send.
     */
    public static function matches(?string $a, ?string $b): bool
    {
        $a = static::normalize($a);
        $b = static::normalize($b);

        if (blank($a) || blank($b)) {
            return false;
        }

        return static::comparable($a) === static::comparable($b);
    }

    /**
     * Every spelling the same line can be stored under.
     *
     * `matches()` answers the question for two numbers already in hand; this
     * answers it for a number against a *column*, which is what a duplicate
     * check needs — `whereIn('whatsapp_number', variants($number))` uses the
     * existing `[organization_id, whatsapp_number]` index instead of loading
     * the organization's customers to compare them in PHP.
     *
     * A Brazilian mobile comes back from Meta with and without the ninth
     * digit, so both are real spellings of one line; anything else has exactly
     * one, for the same reason `comparable()` leaves it alone.
     *
     * @return array<int, string>
     */
    public static function variants(?string $number): array
    {
        $digits = static::normalize($number);

        if (blank($digits)) {
            return [];
        }

        $short = static::comparable($digits);

        return preg_match('/^55(\d{2})(\d{8})$/', $short, $parts)
            ? [$short, '55'.$parts[1].'9'.$parts[2]]
            : [$digits];
    }

    /**
     * Every spelling to look for when the number was **typed**, not received.
     *
     * `variants()` answers for a number the app already stored, and everything
     * the webhook writes is E.164 because that is the only shape Meta sends.
     * Nobody types it that way. A salesperson asking the assistant for
     * "o 20981234567" writes the number the way they would dial it — no country
     * code — and that string is equal to nothing at all in the column.
     *
     * **Completing it is a length question, never a "starts with 55" one.** 55
     * is also a real area code (Santa Maria, RS), so `5520345678` is a local
     * number missing its country code rather than an international one already
     * carrying it. Ten or eleven digits is an area code plus a subscriber
     * number; twelve or thirteen already carries the country.
     *
     * Both readings are searched, because both can be in the column: the
     * webhook always writes E.164, but `UpdateCustomerRequest` accepts any 10
     * to 15 digits, so a number filled in by hand sits there exactly as typed.
     *
     * @return array<int, string>
     */
    public static function searchVariants(?string $number): array
    {
        $digits = static::normalize($number);

        if (blank($digits)) {
            return [];
        }

        $completed = in_array(strlen($digits), [10, 11], true)
            ? '55'.$digits
            : $digits;

        return array_values(array_unique([
            ...static::variants($digits),
            ...static::variants($completed),
        ]));
    }

    /**
     * The form both spellings collapse into: a Brazilian mobile without its
     * ninth digit.
     *
     * 55 + two-digit area code + `9` + eight digits is the only shape that gets
     * folded. A landline never starts its subscriber part with 9, and anything
     * outside Brazil is left exactly as it came — guessing at another country's
     * numbering plan is how two different lines start comparing equal.
     */
    private static function comparable(string $digits): string
    {
        return preg_match('/^55(\d{2})9(\d{8})$/', $digits, $parts)
            ? '55'.$parts[1].$parts[2]
            : $digits;
    }

    /**
     * The same number, spelled the way a Brazilian would read it back.
     *
     * Only Brazilian numbers get grouped — the product is Brazil-only, and
     * guessing at another country's grouping would print something that looks
     * wrong to whoever owns that number. Anything else falls back to "+digits",
     * which is never wrong, only plain.
     */
    public static function display(?string $number): string
    {
        $digits = static::normalize($number);

        if (blank($digits)) {
            return '';
        }

        // 55 + 2-digit area code + 8 or 9 subscriber digits.
        if (preg_match('/^55(\d{2})(\d{4,5})(\d{4})$/', $digits, $parts)) {
            return "+55 {$parts[1]} {$parts[2]}-{$parts[3]}";
        }

        return '+'.$digits;
    }
}
