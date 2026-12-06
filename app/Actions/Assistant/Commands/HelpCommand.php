<?php

namespace App\Actions\Assistant\Commands;

use App\Enums\AssistantIntent;
use App\Models\Customer;
use App\Models\User;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Shortcuts;

/**
 * What the assistant can do — and the landing place for anything it did not
 * understand.
 *
 * That double duty is deliberate. In a chat product the fallback message is
 * most of the perceived quality: "não entendi" teaches nothing and invites the
 * same failed phrasing again, while a short menu turns a miss into the next
 * successful command.
 */
class HelpCommand implements AssistantCommand
{
    public function __construct(
        private readonly Shortcuts $shortcuts,
    ) {}

    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $examples = collect(AssistantIntent::cases())
            ->map(fn (AssistantIntent $intent) => $intent->example())
            ->filter()
            ->all();

        return Reply::compose([
            'Me pergunte sobre seus clientes, do jeito que vier à cabeça. Por exemplo:',
            '',
            Reply::bullets($examples, limit: count($examples)),
            '',
            // The shortcuts are worth advertising precisely because they are
            // unguessable: nobody types "br do João" on a hunch. They come from
            // the parser's own table, so the menu cannot promise a form that
            // stopped working.
            'Com pressa, os atalhos: '.collect($this->shortcuts->hints())
                ->map(fn (string $hint) => "*{$hint}*")
                ->implode(' · '),
        ]);
    }
}
