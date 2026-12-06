<?php

namespace App\Support\Assistant;

use App\Enums\AssistantIntent;
use App\Models\AssistantMessage;

/**
 * A write that has been read but not performed.
 *
 * It exists because two things happen between understanding a write and doing
 * it, and both need the same object: it is stated back for a yes, and it is
 * stored on the outbound message while that yes is awaited. Minutes may pass —
 * so what gets stored is the *fields*, never a model, and `fromArray()` is
 * deliberately forgiving: a draft that no longer reads back is treated as no
 * draft, the way `tryFrom` treats an intent the model invented.
 *
 * The customer id is here rather than a customer, and it is re-read inside the
 * tenant and put through the policy before anything is written. The row may
 * have been deleted or reassigned since the question was asked.
 */
final class Draft
{
    public function __construct(
        public readonly AssistantIntent $intent,
        public readonly int $customerId,
        /** @var array<string, mixed> what the command will create, already parsed */
        public readonly array $fields,
    ) {}

    /**
     * How long a stated-back draft stays answerable. The same ten minutes as a
     * numbered list, because it is the same kind of thing: a question waiting
     * for an answer, not a subject the conversation is about.
     */
    public const TTL_MINUTES = 10;

    public function field(string $key): mixed
    {
        return $this->fields[$key] ?? null;
    }

    /**
     * The draft parked on an outbound message, waiting for a yes.
     *
     * One shape for both the write somebody typed and the one a read offered —
     * the intent comes off the draft rather than off the message, because
     * those are the same thing for a typed write and are not for an offered
     * one ("próximo passo" offering a task).
     *
     * It lives here rather than on `HandleAssistantCommand` because **a reply
     * that offers something is not always sent from there**. An answer too
     * slow to compute inline is promised, computed on a chain, and delivered
     * by a job calling `SendAssistantReply` directly — and that job has to be
     * able to build this, or the offer it prints is a sentence with nothing
     * behind it: the salesperson answers "sim" and reaches the help menu,
     * because `lastPendingWriteFor()` finds no offer on the message.
     *
     * @return array<string, mixed>
     */
    public function toOffer(): array
    {
        return [
            'kind' => AssistantMessage::OFFER_WRITE,
            'intent' => $this->intent->value,
            'draft' => $this->toArray(),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->toDateTimeString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'intent' => $this->intent->value,
            'customer_id' => $this->customerId,
            'fields' => $this->fields,
        ];
    }

    /**
     * Reads a draft back off an outbound message's metadata.
     *
     * Null for anything that is not one any more — an intent that stopped
     * existing, an intent that stopped writing, a customer id that is not a
     * number. None of those should happen; all of them are cheaper to answer
     * with "nothing pending" than to throw on a queue nobody is watching.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_array($data['fields'] ?? null)) {
            return null;
        }

        $intent = AssistantIntent::tryFrom((string) ($data['intent'] ?? ''));
        $customerId = filter_var($data['customer_id'] ?? null, FILTER_VALIDATE_INT);

        if (! $intent?->writes() || $customerId === false) {
            return null;
        }

        return new self($intent, $customerId, $data['fields']);
    }
}
