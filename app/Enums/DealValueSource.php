<?php

namespace App\Enums;

/**
 * How a deal's figure got there — and therefore whether it may be believed.
 *
 * A number lifted out of a conversation is a **candidate**, never a fact. "Eles
 * me ofereceram por 12 mil" is the competitor's price; "dá pra parcelar em 3 de
 * 4?" is an instalment; "de 8 a 12 mil" is a range. Written straight into
 * `value_cents` any of the three becomes this deal's value, and from there it
 * becomes a line in the owner's pipeline report — wrong, precise-looking, and
 * traceable to nothing.
 *
 * So the column records where the figure came from, `value_interaction_id`
 * records the message it was read out of, and everything that adds money up
 * asks this first. `Extracted` is shown as a question the salesperson answers
 * in one tap; `Informed` is what a person actually stated.
 */
enum DealValueSource: string
{
    /** A person typed it, or confirmed a proposed one. */
    case Informed = 'informed';

    /** Read out of the conversation, and not yet confirmed by anybody. */
    case Extracted = 'extracted';

    /**
     * Whether a report may treat the figure as this deal's value.
     *
     * The one question this enum exists to answer, so it is asked by name
     * rather than by comparing cases at each call site.
     */
    public function trustworthy(): bool
    {
        return $this === self::Informed;
    }

    public function label(): string
    {
        return match ($this) {
            self::Informed => 'Informado',
            self::Extracted => 'Sugerido pela conversa',
        };
    }
}
