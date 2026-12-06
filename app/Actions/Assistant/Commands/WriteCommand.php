<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\User;
use App\Support\Assistant\Draft;
use App\Support\Assistant\Written;

/**
 * One thing the assistant can change.
 *
 * Deliberately **not** an `AssistantCommand`. A read takes a seller and a
 * customer and answers a string; a write takes words to write, may have to ask
 * before doing anything, and has to hand back what it created so `desfazer` can
 * find it again. Folding both into one interface would mean every read command
 * growing two arguments it has no use for.
 *
 * The split into `draft()` and `commit()` is what makes the confirmation
 * possible at all: reading the message and performing the write are separated
 * by a round trip through WhatsApp, and minutes may pass between them. A draft
 * is therefore plain data (`Draft::toArray()`), stored on the outbound message
 * and read back inside the tenant, with the customer re-resolved and put
 * through the policy again before `commit()` is reached.
 */
interface WriteCommand
{
    /**
     * Reads the payload into something writable, or null when there is nothing
     * usable in it yet — an empty tail, or a payload that was only a date.
     */
    public function draft(Customer $customer, ?string $payload, ?string $hint): ?Draft;

    /**
     * The question asked before a draft the *model* produced is committed.
     * Never shown for one the grammar produced, which commits straight away.
     */
    public function preview(Customer $customer, Draft $draft): string;

    /**
     * Performs it. The caller has already checked the policy.
     */
    public function commit(User $seller, Customer $customer, Draft $draft): Written;

    /**
     * What to say when the command word arrived with nothing after it.
     */
    public function missing(Customer $customer): string;
}
