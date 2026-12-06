<?php

namespace App\Support\Customers;

use App\Models\Interaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a visitor holding a live link is shown, read inside the owner's
 * organization and carried out of it. Nothing on it reaches back into the
 * tenant: the page renders from these values alone.
 */
final readonly class SharedConversation
{
    /**
     * @param  Collection<int, Interaction>  $messages  oldest first; empty when only peeked
     */
    public function __construct(
        public string $ownerName,
        public string $customerName,
        public Carbon $expiresAt,
        public Collection $messages,
        public int $withdrawn = 0,
    ) {}

    public function ownerFirstName(): string
    {
        return str($this->ownerName)->before(' ')->toString();
    }
}
