<?php

namespace App\Actions\Deals;

use App\Enums\DealValueSource;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Support\Conversation\ProposedDeal;

/**
 * Turns "this conversation is about buying something" into a negócio on the
 * board — or, far more often, into nothing at all.
 *
 * A task and a promise come out of one sentence: the evidence is a message, and
 * it is either there or it is not. A deal is a **state that spans the
 * conversation**, which is what makes it the hard one, and the three decisions
 * below are where that difficulty lives.
 *
 * ## It opens one only when the customer has none
 *
 * A customer with an open deal is already being negotiated with, and a second
 * one opened from the same thread is the same negotiation counted twice — which
 * inflates the board and, once values arrive, the pipeline total. So an
 * existing open deal is *enriched* rather than duplicated.
 *
 * With **several** open, nothing happens at all. That is `Customer::soleOpenDeal()`
 * and it is the same rule `LogInteraction` files a dictated call under: the
 * conversation names a product, two live negotiations could both be it, and
 * nothing in the text says which. Filing it under the wrong one is worse than
 * leaving it alone, because a wrong deal is acted on and a missing one is asked
 * about.
 *
 * ## It lands on the first step, never a later one
 *
 * The ladder's first stage exists for this. A deal read out of "quanto custa?"
 * is a *maybe*, and putting it straight into "Negociando" would fill the real
 * pipeline with people who asked a price and vanished. On "Interesse" it is
 * visible, countable and cheap to dismiss.
 *
 * ## The value is proposed, never stated
 *
 * `DealValueSource::Extracted` is what says so, and `hasStatedValue()` is what
 * keeps it out of every total. It is also written **only when the deal has no
 * value yet**: a figure a person confirmed must never be overwritten by a later
 * guess, and the conversation is re-read on every sweep.
 */
class RecordDealFromConversation
{
    /**
     * @return ?Deal the deal opened or enriched, null when nothing was written
     */
    public function handle(Customer $customer, ?ProposedDeal $proposed): ?Deal
    {
        if (! $proposed) {
            return null;
        }

        $open = $customer->deals()->open()->limit(2)->get();

        if ($open->count() > 1) {
            return null;
        }

        $deal = $open->first() ?? Deal::start($customer, [
            // The salesperson the customer belongs to. Deliberately not
            // `auth()->id()`: this runs on a queue with nobody signed in, and
            // `assigned_to` is the column every "minha carteira" screen filters
            // on — a deal owned by nobody is one that appears on no list.
            'user_id' => $customer->assigned_to,
            'title' => $proposed->title,
        ]);

        $this->price($deal, $proposed);

        return $deal;
    }

    /**
     * Only when there is no figure yet, and always as a proposal.
     *
     * The sweep re-reads the same conversation as it grows, so without the
     * first check a value somebody confirmed on Monday would be replaced by
     * whatever the model read on Tuesday — silently, and in the direction of
     * the guess.
     */
    private function price(Deal $deal, ProposedDeal $proposed): void
    {
        if (! $proposed->hasValue() || $deal->value_cents !== null) {
            return;
        }

        $deal->priceAt(
            $proposed->valueCents,
            DealValueSource::Extracted,
            // Looked up on the model rather than through the deal's own
            // relation: the message named a price *before* any deal existed, so
            // its `deal_id` is null and `$deal->interactions()` would find
            // nothing. The id came out of the window this customer's
            // conversation built, and the organization scope keeps it honest.
            $proposed->valueInteractionId ? Interaction::find($proposed->valueInteractionId) : null,
        );
    }
}
