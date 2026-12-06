<?php

namespace App\Support\Assistant;

use App\Actions\Assistant\Commands\AgendaCommand;
use App\Actions\Assistant\Commands\AskCommand;
use App\Actions\Assistant\Commands\AssistantCommand;
use App\Actions\Assistant\Commands\CompleteTaskCommand;
use App\Actions\Assistant\Commands\ContactCommand;
use App\Actions\Assistant\Commands\ConversationSummaryCommand;
use App\Actions\Assistant\Commands\CreateEventCommand;
use App\Actions\Assistant\Commands\CreateTaskCommand;
use App\Actions\Assistant\Commands\HelpCommand;
use App\Actions\Assistant\Commands\LastContactCommand;
use App\Actions\Assistant\Commands\LogInteractionCommand;
use App\Actions\Assistant\Commands\NextStepCommand;
use App\Actions\Assistant\Commands\ResumeCommand;
use App\Actions\Assistant\Commands\StaleCustomersCommand;
use App\Actions\Assistant\Commands\StopCommand;
use App\Actions\Assistant\Commands\UndoCommand;
use App\Actions\Assistant\Commands\WriteCommand;
use App\Enums\AssistantIntent;
use InvalidArgumentException;

/**
 * Intent → the class that answers it.
 *
 * A `match` rather than a container binding per intent: the mapping is the
 * feature's table of contents, and having it in one readable block is worth
 * more than the indirection. Resolution still goes through the container, so
 * the commands keep their constructor injection.
 *
 * Two tables, because reads and writes have different shapes. A read answers a
 * string from a seller and a customer; a write also takes what to write, may
 * have to ask before doing it, and hands back the record it created. Keeping
 * `for()` total over every intent is what makes an intent added later
 * impossible to forget — it is a compile-time error on the `match`, not a
 * runtime surprise on a queue.
 */
class CommandRegistry
{
    public function for(AssistantIntent $intent): AssistantCommand
    {
        return app(match ($intent) {
            // One answer to "quem é" and "o que falamos": the conversation
            // read, which exists for every customer with a history. The
            // on-demand briefing it used to generate is gone
            // (docs-and-specs/customer-ficha-phase-2.md).
            AssistantIntent::Briefing => ConversationSummaryCommand::class,
            AssistantIntent::Contact => ContactCommand::class,
            AssistantIntent::ConversationSummary => ConversationSummaryCommand::class,
            AssistantIntent::LastContact => LastContactCommand::class,
            AssistantIntent::NextStep => NextStepCommand::class,
            AssistantIntent::StaleCustomers => StaleCustomersCommand::class,
            AssistantIntent::Agenda => AgendaCommand::class,

            // A read in this table although it changes something, and that is
            // the point of it being here rather than in `writer()` below: it
            // closes a row the salesperson was already shown, by number or by
            // words that match exactly one, so there is no draft and nothing to
            // confirm. {@see CompleteTaskCommand}
            AssistantIntent::CompleteTask => CompleteTaskCommand::class,
            AssistantIntent::Stop => StopCommand::class,
            AssistantIntent::Resume => ResumeCommand::class,
            AssistantIntent::Undo => UndoCommand::class,
            AssistantIntent::Help => HelpCommand::class,

            // Unreachable: `HandleAssistantCommand` sends a write to `writer()`
            // before it gets here. Mapped to the menu rather than left to throw,
            // for the same reason intents are read back with `tryFrom` — a wrong
            // turn on this channel should degrade to "here is what I can do",
            // never to a fatal on a worker nobody is watching.
            AssistantIntent::Question => AskCommand::class,

            AssistantIntent::CreateTask,
            AssistantIntent::CreateEvent,
            AssistantIntent::LogInteraction => HelpCommand::class,
        });
    }

    /**
     * The other table: intents that change something.
     */
    public function writer(AssistantIntent $intent): WriteCommand
    {
        return app(match ($intent) {
            AssistantIntent::CreateTask => CreateTaskCommand::class,
            AssistantIntent::CreateEvent => CreateEventCommand::class,
            AssistantIntent::LogInteraction => LogInteractionCommand::class,
            default => throw new InvalidArgumentException("[{$intent->value}] is not a write."),
        });
    }
}
