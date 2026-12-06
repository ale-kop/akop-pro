<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Support\Assistant\DueDate;
use App\Support\Assistant\Reply;
use Illuminate\Support\Str;

/**
 * "Quando falei com o Marcos pela última vez?"
 *
 * **Nothing here asks a model, and that is the point of the command existing at
 * all.** The question has exactly one right answer and it is sitting in a
 * timestamp. Sent to `pergunta` it costs a call, comes back as prose, and
 * carries a model's arithmetic over dates — the trade `DueDate` already refuses
 * on the write side, for the same three reasons.
 *
 * It is also the honest answer to a customer with no history: "nenhuma conversa
 * registrada" is a fact PHP can state, where a retrieval over a dossier would
 * find the nearest paragraph and answer with it.
 */
class LastContactCommand implements AssistantCommand
{
    /**
     * How much of the last message is quoted back. Enough to recognize the
     * conversation, short enough that the answer stays one glance.
     */
    private const QUOTE_LENGTH = 220;

    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $last = $customer->latestInteraction;

        if (! $last) {
            return Reply::compose([
                "Nenhuma conversa registrada com {$customer->name} ainda.",
            ], $customer);
        }

        $lines = [
            "*{$customer->name}*",
            '',
            'Última conversa: '.$this->when($last).' — '.DueDate::describe($last->occurred_at).'.',
        ];

        // Any member may ask about any customer, so the quote is a reading of
        // the message's words and follows the same rule as the timeline: the
        // date is everybody's, the words are the owner's.
        if ($last->textVisibleTo($seller)) {
            $lines[] = '';
            $lines[] = '_"'.Str::limit(Str::squish($last->content), self::QUOTE_LENGTH).'"_ ('.$this->who($last).')';
        }

        return Reply::compose($lines, $customer);
    }

    /**
     * Days as a person says them.
     *
     * "Há 0 dias" is what the arithmetic produces and nobody says; the two
     * nearest days have names and get them.
     */
    private function when(Interaction $interaction): string
    {
        $days = (int) $interaction->occurred_at->startOfDay()->diffInDays(now()->startOfDay());

        return match (true) {
            $days === 0 => 'hoje',
            $days === 1 => 'ontem',
            default => "há {$days} dias",
        };
    }

    /**
     * The same three-way reading every other component uses: a row with no
     * direction is the salesperson's own account of something, not the customer
     * speaking.
     */
    private function who(Interaction $interaction): string
    {
        return match (true) {
            $interaction->outbound() => 'você',
            $interaction->inbound() => 'cliente',
            default => 'registro seu',
        };
    }
}
