<?php

namespace App\Support\Assistant;

use Illuminate\Support\Carbon;

/**
 * When an agenda entry sits: the day, and the hour if somebody said one.
 *
 * {@see DueDate} and {@see StartTime} each read one thing off the end of a
 * sentence, which is what keeps them small and testable — and also what makes
 * neither of them enough on its own, because a person writes both in whichever
 * order comes out of their mouth: "reunião quinta às 15h" and "reunião às 15h
 * quinta" mean the same appointment.
 *
 * So this runs them in both orders, in at most three calls:
 *
 * 1. take an hour off the end, then a date off what is left — "quinta às 15h";
 * 2. if no hour trailed, the date came last, so take the date off first and try
 *    the hour on the remainder — "às 15h quinta".
 *
 * Nothing here parses anything itself, and nothing here asks a model. It is the
 * composition and only the composition — a fourth reader of these two classes
 * would otherwise write this loop again, slightly differently, and the phone and
 * the screen would start disagreeing about what "quinta às 15h" means.
 */
final class Moment
{
    /**
     * Splits a payload into what it says, what day, and what time.
     *
     * @return array{0: string, 1: ?Carbon, 2: ?string} the title, the date, and "H:i"
     */
    public static function extract(string $text): array
    {
        [$rest, $time] = StartTime::extract($text);
        [$rest, $date] = DueDate::extract($rest);

        if ($time !== null) {
            return [$rest, $date, $time];
        }

        // The hour was behind the date rather than after it. Trying it only now
        // — and only on what the date left behind — is what stops "dia 15" from
        // being read as a quarter past three on the first pass.
        [$without, $trailing] = StartTime::extract($rest);

        return $trailing !== null && filled($without)
            ? [$without, $date, $trailing]
            : [$rest, $date, null];
    }

    /**
     * A phrase that is *only* a moment — the customer's own deadline, quoted
     * back out of a conversation by `PendingRequestService`.
     *
     * Unlike `extract()`, nothing is left over here and nothing is meant to be,
     * so both halves go through the `parse()` door that skips the
     * "what remains is the title" rule.
     *
     * The hour still has to come **off** the phrase before the date is read,
     * even though there is no title to protect: every `DueDate` pattern is
     * anchored at the end, so "até sexta às 15h" hides Friday behind the clock
     * and would come back as no date at all.
     *
     * `$on` is the day it was said ({@see DueDate::parse()}).
     *
     * @return array{0: ?Carbon, 1: ?string}
     */
    public static function parse(string $phrase, ?Carbon $on = null): array
    {
        [$withoutTime] = StartTime::extract($phrase);

        return [DueDate::parse($withoutTime, $on), StartTime::parse($phrase)];
    }

    /**
     * `parse()` for a phrase quoted out of a conversation, where the instant it
     * was sent is known: a bare hour still ahead of that instant is that day.
     *
     * "18h" said in the afternoon means today, said by somebody who saw no need to
     * name a day. `parse()` cannot know that, so it returns an hour with no
     * date, and the conversation scan used to give that hour a day of its own:
     * three days out, on its guess. The appointment scan already read it this
     * way; the rule lives here so the two scans cannot read "18h" differently.
     *
     * An hour already gone by is left without a day, because "às 9h" said at
     * noon could be tomorrow or a reference to this morning.
     *
     * @return array{0: ?Carbon, 1: ?string}
     */
    public static function parseSaidAt(string $phrase, Carbon $saidAt): array
    {
        [$date, $time] = self::parse($phrase, $saidAt);

        if (! $date && $time && $time > $saidAt->format('H:i')) {
            $date = $saidAt->copy()->startOfDay();
        }

        return [$date, $time];
    }
}
