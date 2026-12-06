<?php

namespace App\Support\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Searching without asking about accents.
 *
 * "Sônia" and "Sonia" are the same person, "distinção" and "distincao" the same
 * word. Nobody typing a name into WhatsApp while walking reaches for the
 * accented key, and nobody filtering a list expects to be told there is no such
 * customer because of a tilde.
 *
 * It lives here, and not inline at each query, because the two sides of a
 * comparison have to be folded **the same way** — same reasoning as
 * `PhoneNumber`. A `where` that folds the column but not the term silently
 * matches nothing at all, and nothing about the screen says why.
 *
 * The folding itself is PostgreSQL's `unaccent()` (see the migration that
 * installs it), applied to the column and to the bound value alike, so the
 * dictionary decides both sides. `text()` is the PHP counterpart, for a
 * comparison that has already loaded its rows — it uses `Str::ascii()`, the
 * same idiom `Shortcuts` normalizes command words with.
 */
class Unaccented
{
    /**
     * @param  string  $column  a SQL expression written by us — `name`,
     *                          `split_part(name, ' ', 1)`. **Never** anything
     *                          that came from a request: it is interpolated,
     *                          only the value is bound.
     */
    public static function equals(Builder $query, string $column, ?string $value): Builder
    {
        return $query->whereRaw(
            static::sql($column).' = unaccent(lower(?))',
            [(string) $value],
        );
    }

    /**
     * Anywhere inside the column, the `%termo%` of every search box here.
     */
    public static function contains(Builder $query, string $column, ?string $value): Builder
    {
        return $query->whereRaw(
            static::sql($column).' like unaccent(lower(?))',
            ['%'.static::escapeWildcards((string) $value).'%'],
        );
    }

    /**
     * The same folding, in PHP.
     *
     * `Str::ascii()` is a transliteration and not `unaccent()`'s dictionary, so
     * the two can disagree on an exotic character. They are used at different
     * moments — this one only ranks rows the database already returned — and a
     * disagreement there costs a place in a similarity ranking, never a missed
     * row.
     */
    public static function text(?string $value): string
    {
        return Str::of((string) $value)->ascii()->lower()->value();
    }

    private static function sql(string $column): string
    {
        return "unaccent(lower({$column}))";
    }

    /**
     * `%` and `_` are wildcards in LIKE, and a search box is where somebody
     * types a literal one. Escaped with the backslash PostgreSQL's LIKE takes
     * by default.
     */
    private static function escapeWildcards(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
