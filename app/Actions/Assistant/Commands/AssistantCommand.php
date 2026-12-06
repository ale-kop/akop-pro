<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\User;

/**
 * One question the assistant can answer.
 *
 * A command returns **plain text** — what goes into a WhatsApp bubble. Never
 * HTML, never an updatable slot, never a redirect. That is the whole reason
 * these exist instead of the controllers: a controller here would answer with a
 * rendered Blade fragment and a `wantsJson()` branch, because it is built for a
 * browser holding a session.
 *
 * What they must not do is reimplement anything. Every command reads through
 * the same Service the web screens read through, so the answer on the phone can
 * never disagree with the answer on the page.
 */
interface AssistantCommand
{
    /**
     * Two commands need what the salesperson actually typed — a question about
     * a customer, and an agenda asked for a particular day — so every command
     * is handed it and most ignore it.
     *
     * The alternative was a second resolution table beside `writer()` for "a
     * read that takes an argument", and then a third when the next one arrived.
     * One parameter that eight implementations do not read is cheaper than two
     * doors that answer the same kind of question.
     *
     * @param  Customer|null  $customer  resolved by ResolveCustomer, null for the intents that need none
     * @param  string|null  $words  the seller's own sentence, when the intent carries one
     */
    public function handle(User $seller, ?Customer $customer, ?string $words = null): string;
}
