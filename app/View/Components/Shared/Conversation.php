<?php

namespace App\View\Components\Shared;

use App\Support\Customers\SharedConversation;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * The page a shared conversation link opens, in its three states: unavailable
 * (`$conversation` null), closed (`$token` set — who shared and until when,
 * and a button), and open (the messages, from the POST that the button sends).
 *
 * The closed state is what a link preview, a scanner or a forward that was
 * never tapped ever sees, so it carries no words.
 */
class Conversation extends Component
{
    use Renderable;

    public const SLOT_ID = 'shared-conversation-slot';

    public function __construct(
        public ?SharedConversation $conversation = null,
        public ?string $token = null,
    ) {}

    public static function slot(?SharedConversation $conversation): array
    {
        return (new static($conversation))->toSlot();
    }

    public function render()
    {
        return view('shared.partials.conversation', ['slotId' => static::SLOT_ID]);
    }
}
