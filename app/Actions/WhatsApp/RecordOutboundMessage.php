<?php

namespace App\Actions\WhatsApp;

use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\Interaction;
use App\Models\WhatsappNumber;
use App\Support\WhatsApp\PhoneNumber;

/**
 * Records, in the customer's timeline, a message AKOP Pro has just sent through
 * the Cloud API.
 *
 * Nothing else records it, and that is not obvious: `smb_message_echoes` only
 * mirrors what the salesperson types in the phone app, so a message the API sent
 * comes back exclusively as `statuses` receipts. And a receipt is attached by
 * `RecordWhatsAppEvent::recordStatuses()` to an existing Interaction, matched on
 * `metadata->wa_message_id` — with no row to find, it is dropped.
 *
 * So without this write the reply leaves no trace anywhere: the dossier, the
 * scan and the conversation insight all read Interactions, and they would be
 * reading one side of a dialogue while believing they see the whole of it.
 *
 * Only `SendWhatsAppMessage::from()` calls it — a send through the customer's
 * own connected number. AKOP Pro's own number sends the *salesperson* nudges
 * ("time to talk to Fulano"), and those are not conversations with a lead:
 * recording them would open a customer whose phone is the salesperson's.
 */
class RecordOutboundMessage
{
    public function __construct(private readonly ResolveWhatsAppCustomer $resolveCustomer) {}

    /**
     * @param  array<string, mixed>  $response  what the Cloud API answered — it carries the message id
     */
    public function handle(
        string $to,
        string $body,
        array $response,
        ?string $phoneNumberId = null,
    ): ?Interaction {
        $whatsappNumber = $this->normalize($to);

        if (blank($whatsappNumber)) {
            return null;
        }

        $messageId = $response['messages'][0]['id'] ?? null;

        // Meta's id is the deduplication key on every other path too. Here it
        // guards the case where the same message reaches us twice: a send
        // retried after a timeout, and the history import, which does carry
        // what the business sent.
        if ($messageId && $existing = Interaction::firstWhere('metadata->wa_message_id', $messageId)) {
            return $existing;
        }

        $number = filled($phoneNumberId)
            ? WhatsappNumber::firstWhere('phone_number_id', $phoneNumberId)
            : null;

        // Whose line it is, never who pressed the button — the same answer the
        // webhook writes on every other message through this number. `user_id`
        // decides who may read the message's text (`Interaction::textVisibleTo()`),
        // so a colleague sending through somebody's line would otherwise take the
        // row from its owner and give it to themselves.
        $userId = $number?->user_id;

        // Writing to someone is as much a reason to open a record as hearing
        // from them, and it has to be the same record: the resolver the
        // inbound paths use, so a reply to a colleague lands in the thread
        // their messages land in, and a reserved number in nothing.
        $customer = $this->resolveCustomer->handle($whatsappNumber, null, $userId, fn () => $userId);

        if (! $customer) {
            return null;
        }

        $interaction = Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $userId,
            'type' => InteractionType::WhatsApp,
            'content' => $body,
            'occurred_at' => now(),
            'metadata' => [
                'wa_message_id' => $messageId,
                'wa_phone_number_id' => $phoneNumberId,
                'direction' => 'out',
                'type' => 'text',
            ],
        ]);

        // The same rolling re-read the inbound path queues: what the salesperson
        // answered changes the reading of the conversation as much as what the
        // customer asked.
        AnalyzeConversationHistory::queueFor($customer);

        return $interaction;
    }

    /**
     * The same shape the webhook stores, or the customer would be looked up by
     * one format and created under another.
     */
    private function normalize(string $number): string
    {
        return PhoneNumber::normalize($number);
    }
}
