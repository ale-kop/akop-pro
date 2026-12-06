<?php

namespace App\Actions\Assistant\Commands;

use App\Actions\Customers\LogInteraction;
use App\Enums\AssistantIntent;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Support\Assistant\Draft;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Written;
use Illuminate\Support\Str;

/**
 * "ligação com a Ana: ela vai levar pro comitê na terça"
 *
 * The row is an ordinary `Interaction`, and reusing that table rather than
 * inventing a second one is the whole design. `InteractionType` has carried
 * `Call`, `Note` and `Meeting` since the table was created; until this command
 * existed, nothing in the application could write one — the only two writers
 * were the WhatsApp webhook and our own outbound sender.
 *
 * Three things follow from the reuse, and none of them needed code:
 *
 * - `Customer::latestInteraction()` is type-agnostic, and it is what
 *   `DashboardOverviewService::needsFollowUp()` reads — the dashboard strip,
 *   "quem está parado?" and the 08:00 digest alike. Logging a call is what
 *   finally stops the nag for a salesperson who works the phone.
 * - `ConversationInsightService` labels every line `vendedor`, `cliente` or
 *   `registro`, the last one being anything with no `direction` in its
 *   metadata. A dictated note therefore reaches the model marked as the
 *   seller's account of the conversation rather than as the customer's own
 *   words — which is what keeps it from being read as how the customer
 *   writes.
 * - `Dossier` reads it in the context's bucket or the general one.
 */
class LogInteractionCommand implements WriteCommand
{
    public function __construct(
        private readonly LogInteraction $log,
    ) {}

    /**
     * Matches the sandbox form's own ceiling. `content` is `text`, so this is
     * about what belongs in a CRM note, not about what fits.
     */
    private const MAX_CONTENT = 2000;

    public function draft(Customer $customer, ?string $payload, ?string $hint): ?Draft
    {
        $content = Str::limit(Str::squish((string) $payload), self::MAX_CONTENT, '');

        if (blank($content)) {
            return null;
        }

        return new Draft(AssistantIntent::LogInteraction, $customer->getKey(), [
            'type' => $this->type($hint)->value,
            'content' => $content,
        ]);
    }

    public function preview(Customer $customer, Draft $draft): string
    {
        return Reply::compose([
            'Registrar no histórico?',
            '',
            "👤 *{$customer->name}*",
            '📌 '.$this->type($draft->field('type'))->label(),
            '📝 '.$draft->field('content'),
            '',
            'Responda *sim* ou *não*.',
        ]);
    }

    public function commit(User $seller, Customer $customer, Draft $draft): Written
    {
        $type = $this->type($draft->field('type'));

        // The same Action the customer screen writes through, so the row a
        // dictated call produces cannot differ from the row a typed one does.
        $interaction = $this->log->handle(
            $customer,
            $seller,
            $type,
            $draft->field('content'),
            Interaction::SOURCE_ASSISTANT,
        );

        return new Written(
            Reply::compose([
                "📌 Registrado em *{$customer->name}* — {$type->label()}, ".now()->format('d/m \à\s H:i').'.',
                '',
                'Se não era isso, responda *desfazer*.',
            ], $customer),
            Written::INTERACTION,
            $interaction->getKey(),
        );
    }

    public function missing(Customer $customer): string
    {
        return "O que você quer registrar no histórico do {$customer->name}? ".
            'Exemplo: *ligação com o '.Str::before($customer->name, ' ').': pediu desconto de 10%*';
    }

    /**
     * The word the salesperson reached for is the kind of interaction it
     * becomes — "liguei" is a Ligação, "anota" is a Nota.
     *
     * Read through `tryFrom` against a closed vocabulary and defaulted rather
     * than validated, for the same reason `AssistantIntent` is: the hint may
     * have come from a model, and a value it invented has to degrade to the
     * blandest true answer instead of throwing on a queue nobody is watching.
     * Mislabelling a note is a cosmetic error; refusing to record what somebody
     * just said on the phone is not.
     */
    private function type(?string $hint): InteractionType
    {
        return InteractionType::tryFrom((string) $hint) ?? match ($hint) {
            'ligacao', 'liguei' => InteractionType::Call,
            'reuniao', 'visita' => InteractionType::Meeting,
            'conversei' => InteractionType::Call,
            default => InteractionType::Note,
        };
    }
}
