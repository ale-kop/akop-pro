<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\User;
use App\Services\Customers\CustomerAnswerService;
use App\Support\Assistant\Reply;

/**
 * "O que a Ana achou do preço?"
 *
 * The command that cannot be answered from the intent alone. Every other read
 * can — a briefing is a briefing — and this one is the question itself.
 *
 * The words travel as `Understanding::$payload`, the same field a write's text
 * travels in and under the same rule: the seller's own sentence on its way
 * somewhere, never a string anything is searched by.
 */
class AskCommand implements AssistantCommand
{
    public function __construct(
        private readonly CustomerAnswerService $answers,
    ) {}

    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        if (blank($words)) {
            // The classifier read a question and could not say what was asked.
            // Cheaper to ask again than to answer something nobody asked.
            return Reply::compose([
                "Entendi que é sobre o {$customer->name}, mas não peguei a pergunta. Pode escrever de novo?",
            ], $customer);
        }

        $answer = $this->answers->ask($customer, $words);

        return Reply::compose([
            "*Sobre {$customer->name}*",
            '',
            // Above the answer, not below it. A caveat read after two sentences
            // of prose arrives once the prose has already been believed.
            $answer->found ? null : '_Isso não está no registro deste cliente._',
            $answer->found ? null : '',
            $answer->text,
        ], $customer);
    }
}
