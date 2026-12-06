<?php

namespace App\Support\Assistant;

use App\Models\Customer;
use Illuminate\Support\Str;

/**
 * Shapes what a command returns into something WhatsApp will actually deliver.
 *
 * Two constraints every reply shares, which is why they live here instead of in
 * each command. WhatsApp refuses a body over 4096 characters — and a briefing
 * rendered as text goes past that without trying — so a reply that outgrows the
 * bubble has to end in the app rather than be silently rejected. And a deep
 * link to the record is worth more than the tail it replaces: the tail is
 * prose, the link is the whole thing plus everything the reply left out.
 */
class Reply
{
    /**
     * WhatsApp's own limit for a text body.
     */
    public const MAX_LENGTH = 4096;

    /**
     * Assembles a reply out of lines, dropping the empty ones, and makes sure
     * it fits.
     *
     * @param  array<int, string|null>  $lines
     */
    public static function compose(array $lines, ?Customer $customer = null): string
    {
        $body = trim(implode("\n", array_filter(
            $lines,
            fn (?string $line) => $line !== null && $line !== false,
        )));

        // Collapse the blank runs that array_filter leaves behind when a whole
        // optional section resolved to nothing.
        $body = preg_replace("/\n{3,}/", "\n\n", $body);

        return static::fit($body, $customer);
    }

    /**
     * A bullet list, in the only markup WhatsApp renders.
     *
     * @param  array<int, mixed>  $items
     */
    public static function bullets(array $items, int $limit = 5): string
    {
        return collect($items)
            ->filter(fn ($item) => filled($item))
            ->take($limit)
            ->map(fn ($item) => '• '.Str::of((string) $item)->squish())
            ->implode("\n");
    }

    /**
     * Truncates to WhatsApp's limit, leaving room for the link that replaces
     * what was cut.
     *
     * The link is appended whether or not anything was truncated when a
     * customer is in play — from a phone, "open the record" is the next thing
     * the person wants regardless.
     */
    public static function fit(string $body, ?Customer $customer = null): string
    {
        $link = $customer ? "\n\n".route('customers.show', $customer) : '';

        $room = static::MAX_LENGTH - Str::length($link);

        if (Str::length($body) > $room) {
            // The ellipsis is part of the budget, hence the -1.
            $body = Str::limit($body, $room - 1, '…');
        }

        return $body.$link;
    }
}
