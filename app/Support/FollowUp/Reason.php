<?php

namespace App\Support\FollowUp;

use App\Enums\FollowUpSignal;
use App\Models\AgendaEntry;
use App\Models\Deal;
use Illuminate\Support\Carbon;

/**
 * One thing on record that went cold for a customer — a single row read for a
 * single reason. A customer can have several; {@see Question} is what the home
 * makes of all of them together.
 */
final readonly class Reason
{
    public function __construct(
        public FollowUpSignal $signal,
        public Deal|AgendaEntry $subject,
        /** What the count is from: the due day, the stage entry, the last contact. */
        public Carbon $since,
        /**
         * When it actually went cold: the day after the due day, the stage
         * entry plus the stage's limit, the last contact plus a week. Not
         * `since` — a deal three days into a two-day stage went cold yesterday,
         * one thirty days into a thirty-day stage went cold today.
         */
        public Carbon $coldSince,
        /** One line, for the list on the left of the card. */
        public string $line,
    ) {}

    /**
     * What an answer stores to quiet exactly this reason.
     */
    public function key(): string
    {
        return $this->signal->value.':'.$this->subject->getKey();
    }

    /**
     * The more urgent of two reasons: by signal first, then the one that went
     * cold **most recently** — the most salvageable, not the most abandoned. A
     * task forgotten since March is not what the morning should open with.
     */
    public function outranks(self $other): bool
    {
        return $this->signal->priority() !== $other->signal->priority()
            ? $this->signal->priority() < $other->signal->priority()
            : $this->coldSince->gt($other->coldSince);
    }
}
