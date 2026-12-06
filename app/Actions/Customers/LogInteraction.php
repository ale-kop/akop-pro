<?php

namespace App\Actions\Customers;

use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Puts something that happened away from WhatsApp into a customer's history.
 *
 * An Action rather than two `create()` calls because there are two entry points
 * — the customer screen and the assistant's `registro` command — and the shape
 * of the row is a set of decisions, not a set of columns. A second copy of it
 * had already drifted once before this class existed: the assistant attached the
 * open context and the screen did not, so the same phone call landed under the
 * deal when it was dictated and under "contato geral" when it was typed, and the
 * dossier read them differently for no reason anybody could have found.
 *
 * Three of those decisions are load-bearing and none is obvious from the call
 * site, which is the rest of the argument for one implementation:
 *
 * - **No `direction`.** This was neither sent nor received through us, and
 *   `ConversationInsightService` reads that absence as `registro` — the
 *   seller's account of a conversation rather than the customer's own words.
 *   Without it a dictated summary reaches the conversation read as the
 *   customer's own words — its tone, its topics.
 * - **`metadata->source`** is what `Interaction::loggedByHand()` reads to decide
 *   whether a row may be deleted. A message the webhook recorded never may be.
 * - **The context, only when there is exactly one it could be.**
 */
class LogInteraction
{
    public function handle(
        Customer $customer,
        ?User $author,
        InteractionType $type,
        string $content,
        string $source,
    ): Interaction {
        $interaction = $customer->interactions()->create([
            'user_id' => $author?->getKey(),
            'deal_id' => $customer->soleOpenDeal()?->getKey(),
            'type' => $type,
            'content' => $content,
            'occurred_at' => now(),
            'metadata' => ['source' => $source],
        ]);

        // After the commit, or the read could run before the row exists.
        DB::afterCommit(fn () => AnalyzeConversationHistory::queueFor($customer));

        return $interaction;
    }

    /**
     * The deal this belongs to, when there is exactly one it could be.
     *
     * `Dossier` buckets interactions by context, and a call
     * about the only live negotiation belongs in that bucket rather than under
     * "contato geral". With none or several open, guessing would file it under
     * the wrong deal — and the general bucket already reads correctly.
     */
}
