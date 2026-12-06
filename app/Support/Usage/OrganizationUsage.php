<?php

namespace App\Support\Usage;

use Illuminate\Support\Carbon;

/**
 * One line of the support console.
 *
 * **It has no `total()`, and that absence is the design.** AKOP Pro's cost and
 * the organization's own consumption are two different people's money — ours to
 * the model providers and to Meta for what the assistant sends, theirs to Meta
 * for what leaves through their own WABA. A single figure mixing them is
 * nobody's invoice, so the object simply offers no way to ask for one: adding
 * them is something a caller has to write out by hand, in full view.
 *
 * **Each payer's cost is a map of currency to micros**, because AKOP's own bill
 * is in two: dollars to the model providers, reais to Meta. Adding those is
 * the same mistake as adding the payers, so the map is as far as it goes —
 * `Money::sumByCurrency()` adds within a currency and no further.
 *
 * `events()` is the exception and stays, because a count of things that
 * happened is not money and answers a real question — how busy is this
 * organization, regardless of who paid.
 *
 * `people` is who is inside, by name and role, so a support agent can tell
 * which organization to enter before entering it. `members()` is its count.
 */
class OrganizationUsage
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?string $description,
        public readonly Carbon $createdAt,
        /** @var list<object{name: string, role: string}> */
        public readonly array $people,
        /** @var array<string, int> micros keyed by currency — never one number, see below */
        public readonly array $akopCost,
        public readonly int $akopEvents,
        public readonly int $akopUnpriced,
        /** @var array<string, int> micros keyed by currency */
        public readonly array $orgCost,
        public readonly int $orgEvents,
        public readonly int $orgUnpriced,
    ) {}

    public function members(): int
    {
        return count($this->people);
    }

    public function events(): int
    {
        return $this->akopEvents + $this->orgEvents;
    }
}
