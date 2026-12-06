<?php

namespace App\Support\Customers;

use App\Models\Interaction;
use Illuminate\Support\Collection;

/**
 * What a prompt about one customer says, and the messages it numbered.
 *
 * The two travel together so a caller cites against the list the model read.
 * Before this, the dossier printed its messages unnumbered and with no author,
 * and the recommendation and the question each appended their own numbered
 * tail of the same messages — so the model read them twice, once without
 * knowing who wrote them, and the numbers it cited belonged to the second copy
 * only.
 */
final class CustomerContext
{
    /**
     * @param  Collection<int, Interaction>  $messages  oldest first; `[n]` in the text is `$messages[n - 1]`
     */
    public function __construct(
        public readonly string $text,
        public readonly Collection $messages,
    ) {}

    /**
     * The interaction a cited `[n]` names, or null.
     *
     * Out of range is dropped rather than clamped: a citation pointing at the
     * wrong line is worse than none, because none at least says so.
     */
    public function interactionId(mixed $index): ?int
    {
        $index = filter_var($index, FILTER_VALIDATE_INT);

        if ($index === false || $index < 1 || $index > $this->messages->count()) {
            return null;
        }

        return $this->messages[$index - 1]->getKey();
    }
}
