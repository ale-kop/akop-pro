<?php

namespace App\Support;

use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Str;

/**
 * A company's CNPJ, stored in one shape.
 *
 * Same argument as {@see PhoneNumber}: a value typed
 * "12345678000190" and a value typed "12.345.678/0001-90" are the same
 * registration, and storing both spellings makes the column useless as a key
 * and the duplicate check blind. The stored shape is the punctuated one the
 * `cnpj` input mask produces and `AnalystDemoSeeder` already wrote, so nothing
 * existing has to be rewritten.
 *
 * **The shape check is deliberately permissive about letters**, and that is not
 * laziness. Receita Federal's alphanumeric CNPJ began being issued in 2026:
 * the first twelve positions may now carry letters, only the two check digits
 * are guaranteed numeric, and the mask is unchanged. A `ctype_digit` rule here
 * would pass every test written against an old registration and refuse the
 * first new one somebody typed — a failure whose only symptom is a customer
 * insisting their CNPJ is valid.
 *
 * The check digits themselves are not verified. Under the alphanumeric rules
 * the modulus runs over each character's ASCII value rather than its digit, so
 * a validator written for the numeric form is wrong for exactly the
 * registrations being issued now, and a wrong validator refusing real documents
 * is worse than none.
 */
class Cnpj
{
    /**
     * Digits and letters only, uppercased — what the two sides of any
     * comparison get folded to before they meet.
     */
    public static function bare(?string $value): string
    {
        return Str::of((string) $value)->replaceMatches('/[^A-Za-z0-9]/', '')->upper()->value();
    }

    /**
     * The stored spelling: `00.000.000/0000-00`.
     *
     * Returns null for anything that is not fourteen characters, so a partial
     * entry never reaches the column half-formatted — the caller validates the
     * shape separately and this one only formats what is already whole.
     */
    public static function format(?string $value): ?string
    {
        $bare = static::bare($value);

        if (! static::isWellFormed($bare)) {
            return null;
        }

        return vsprintf('%s.%s.%s/%s-%s', [
            substr($bare, 0, 2),
            substr($bare, 2, 3),
            substr($bare, 5, 3),
            substr($bare, 8, 4),
            substr($bare, 12, 2),
        ]);
    }

    /**
     * Fourteen characters, the last two numeric — true of both the numeric and
     * the alphanumeric registration.
     */
    public static function isWellFormed(?string $value): bool
    {
        $bare = static::bare($value);

        return strlen($bare) === 14
            && ctype_alnum($bare)
            && ctype_digit(substr($bare, 12, 2));
    }
}
