<?php

namespace App\Actions\Assistant;

use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Enums\AssistantIntent;
use App\Enums\UsageFeature;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\User;
use App\Support\Usage\Measured;

/**
 * Says something back to the salesperson, and writes it into the thread.
 *
 * The one place a reply leaves through, because there are two senders: the job
 * answering a command, and the job delivering a next step minutes after the
 * question that asked for it. Both have to send on AKOP Pro's own number, both
 * have to record the message, and both have to be safe to retry.
 */
class SendAssistantReply
{
    /**
     * How long the customer this reply was about stays the assumed subject of
     * the next message.
     *
     * Longer than a numbered list's ten minutes, because a list is a question
     * waiting for an answer while a subject is just what the conversation is
     * about — and a conversation about one customer runs across a call, a
     * meeting and the walk back. Short enough that the next morning starts
     * clean.
     */
    public const SUBJECT_TTL_MINUTES = 30;

    /**
     * How long `desfazer` can still take a write back.
     *
     * The same half hour as a subject, and for the same reason: it is how long
     * the salesperson is plausibly still in the conversation that produced it.
     * Past that, the record has been on the screen long enough that removing it
     * belongs there, where they can see what they are removing — a blind undo
     * of something written before lunch is worse than no undo at all.
     */
    public const UNDO_TTL_MINUTES = 30;

    public function __construct(
        private readonly SendWhatsAppMessage $sender,
    ) {}

    /**
     * @param  array|null  $pending  an offer this reply is making — a numbered list, or a draft awaiting a yes
     * @param  Customer|null  $subject  who this reply was about, if anyone
     * @param  array|null  $wrote  the record this reply created, if it created one
     */
    public function handle(
        User $seller,
        string $text,
        ?AssistantIntent $intent = null,
        ?array $pending = null,
        ?Customer $subject = null,
        ?array $wrote = null,
    ): void {
        // Free-form and not a template: the salesperson wrote to us, so the 24h
        // window is open by definition. `handle()` and not `from()` — this goes
        // out on AKOP Pro's own number, and recording it as an Interaction would
        // open a customer whose phone is the salesperson's own.
        // Free today — Meta has not charged for a reply inside the window since
        // 2024-11-01 — and billed from 2026-10-01. Metered from the start
        // regardless: the volume is the number that says what October will
        // cost, and it only exists if it was being counted before then.
        $response = Measured::as(UsageFeature::AssistantReply, fn () => $this->sender->handle(
            $seller->whatsapp_number,
            $text,
            config('services.whatsapp.assistant.phone_number_id'),
            config('services.whatsapp.assistant.token'),
        ), owner: $seller->id);

        $messageId = $response['messages'][0]['id'] ?? null;

        $metadata = array_filter([
            'pending' => $pending,
            'last' => $this->subject($intent, $subject),
            'wrote' => $this->wrote($wrote),
        ]);

        $record = [
            'user_id' => $seller->id,
            'direction' => 'out',
            'content' => $text,
            'intent' => $intent?->value,
            'status' => 'done',
            'metadata' => $metadata ?: null,
        ];

        // Idempotent on purpose, and the order is why. The message is already
        // delivered by the time this runs, so an exception here — a repeated id
        // hitting the unique index — would fail the job, retry it, and send the
        // salesperson the same answer a second time. Bookkeeping must never be
        // able to duplicate a send.
        $messageId
            ? AssistantMessage::updateOrCreate(['wa_message_id' => $messageId], $record)
            : AssistantMessage::create($record);
    }

    /**
     * What the next message may assume without being told.
     *
     * Only recorded for the intents that are *about* somebody. "Quem está
     * parado?" names no customer and leaves no subject behind — inheriting it
     * would mean a follow-up about a list gets answered about a person.
     *
     * @return array{intent: string, customer_id: int, expires_at: string}|null
     */
    private function subject(?AssistantIntent $intent, ?Customer $customer): ?array
    {
        if (! $customer || ! $intent?->needsCustomer()) {
            return null;
        }

        return [
            'intent' => $intent->value,
            'customer_id' => $customer->id,
            'expires_at' => now()->addMinutes(self::SUBJECT_TTL_MINUTES)->toDateTimeString(),
        ];
    }

    /**
     * The record this reply just created, stamped with its own deadline.
     *
     * Written here rather than by the command, so that a reply that never left
     * — a send that threw before this point — leaves nothing for `desfazer` to
     * find. The record exists either way; what must not exist is an undo
     * offered by a message nobody received.
     *
     * @return array{type: string, id: int, expires_at: string}|null
     */
    private function wrote(?array $wrote): ?array
    {
        return $wrote ? [
            ...$wrote,
            'expires_at' => now()->addMinutes(self::UNDO_TTL_MINUTES)->toDateTimeString(),
        ] : null;
    }
}
