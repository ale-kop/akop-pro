<?php

namespace App\Models;

use App\Enums\AssistantIntent;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in the thread between a salesperson and AKOP Pro's own number.
 *
 * Both directions live here: what they asked and what we answered. See the
 * create migration for why this is not an `Interaction`.
 */
class AssistantMessage extends Model
{
    use BelongsToOrganization;

    /**
     * How many outbound replies back `lastSubjectFor()` will look for a live
     * subject. Small on purpose: far enough to survive a help reply or a
     * numbered list, short enough that it never becomes a search of the thread.
     */
    private const SUBJECT_LOOKBACK = 5;

    /**
     * The two kinds of question this assistant leaves open. `choice` is the
     * default for a row written before writes existed.
     */
    public const OFFER_CHOICE = 'choice';

    public const OFFER_WRITE = 'write';

    /**
     * A question about one negotiation, waiting for sim / não / ainda.
     *
     * Unlike the other two, this offer is attached to a message *AKOP Pro sent
     * first* — nobody asked for it. That is why it names the deal explicitly
     * rather than leaning on "the customer this thread is about": the thread
     * has no subject yet when the question arrives.
     */
    public const OFFER_CLOSING = 'closing';

    /**
     * "Por quanto?", asked straight after a deal was closed as won.
     *
     * A separate kind from the closing question rather than a second state on
     * it, because only one of the three answers leads here — and an offer that
     * means different things depending on what was said last is one nobody can
     * read back later.
     */
    public const OFFER_DEAL_VALUE = 'deal_value';

    /**
     * "Qual delas?", asked after `concluir` listed what is open.
     *
     * A number answers this and a number answers `OFFER_CHOICE`, which is
     * exactly why they are two kinds rather than one: that one carries customer
     * ids on their way into a command, this one carries agenda entry ids on
     * their way into a completion. One kind for both would mean a stale list
     * from either flow could be answered by the other, and a "2" meant for a
     * customer would tick a task off.
     */
    public const OFFER_COMPLETION = 'completion';

    /**
     * What the `intent` column holds for the pairing message.
     *
     * Not an `AssistantIntent`, deliberately: pairing is not something anybody
     * asks for, it is what the very first message *was*, and the reply to it is
     * the welcome. A constant rather than a literal in the two files that care,
     * because a typo in either one is silent — the welcome simply never fires
     * and the salesperson is answered with the menu.
     */
    public const INTENT_PAIRING = 'pairing';

    /**
     * `ENTRAR <code>` or `TROCAR` from a number that already has an account —
     * handled before the classifier (`RequestOrganizationMove`,
     * `MoveToOrganization`). Recorded so the redelivery guard on
     * `wa_message_id` catches a repeat; never answered by the command job.
     */
    public const INTENT_ORGANIZATION_MOVE = 'organization_move';

    /**
     * `PAREAR <code>` or `TRANSFERIR` from a number that already has an account,
     * when it did not move the number (`TransferSellerNumber`). Recorded for the
     * redelivery guard, like the one above.
     */
    public const INTENT_NUMBER_TRANSFER = 'number_transfer';

    protected $fillable = [
        'organization_id',
        'user_id',
        'direction',
        'content',
        'intent',
        'status',
        'wa_message_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            // Deliberately not cast to AssistantIntent: the column also holds
            // what the classifier answered before we knew whether it was a real
            // intent, and a cast would throw on read rather than degrade. Same
            // reasoning as MessageStatus, which is read through tryFromValue().
            'intent' => 'string',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeInbound(Builder $query): void
    {
        $query->where('direction', 'in');
    }

    public function intent(): ?AssistantIntent
    {
        return AssistantIntent::tryFrom((string) $this->intent);
    }

    /**
     * The offer this message made, while it is still live.
     *
     * Two kinds share the key, because they are the same thing: a question the
     * assistant asked and is waiting on. A **choice** is a numbered list of
     * customers; a **write** is a draft awaiting a yes. Both are read before the
     * classifier, so neither a bare "2" nor a bare "sim" is ever handed to a
     * model that would invent a meaning for it.
     *
     * An absent `kind` reads as a choice, which is what every offer written
     * before writes existed is — a discriminator added later must not orphan
     * the rows in flight when it ships.
     *
     * A stale offer is worse than none: "responda 1" ten minutes later means
     * something else entirely, and answering the earlier question would act on
     * a customer the salesperson has stopped thinking about.
     *
     * @return array<string, mixed>|null
     */
    public function pendingOffer(string $kind): ?array
    {
        $pending = $this->metadata['pending'] ?? null;

        if (! $pending || blank($pending['expires_at'] ?? null)) {
            return null;
        }

        if (($pending['kind'] ?? self::OFFER_CHOICE) !== $kind) {
            return null;
        }

        return now()->lt($pending['expires_at']) ? $pending : null;
    }

    /**
     * @return array{intent: string, candidates: array<int, int>}|null
     */
    public function pendingChoice(): ?array
    {
        $pending = $this->pendingOffer(self::OFFER_CHOICE);

        return $pending ? ['intent' => $pending['intent'], 'candidates' => $pending['candidates']] : null;
    }

    /**
     * The draft this message is waiting for a yes on.
     *
     * @return array{intent: string, draft: array<string, mixed>}|null
     */
    public function pendingWrite(): ?array
    {
        $pending = $this->pendingOffer(self::OFFER_WRITE);

        return $pending ? ['intent' => $pending['intent'], 'draft' => $pending['draft'] ?? []] : null;
    }

    /**
     * The deal this message is waiting for an answer about.
     *
     * @return array{deal_id: int}|null
     */
    public function pendingClosing(): ?array
    {
        $pending = $this->pendingOffer(self::OFFER_CLOSING);

        return $pending ? ['deal_id' => (int) $pending['deal_id']] : null;
    }

    /**
     * The deal this message is waiting for a price on.
     *
     * @return array{deal_id: int}|null
     */
    public function pendingDealValue(): ?array
    {
        $pending = $this->pendingOffer(self::OFFER_DEAL_VALUE);

        return $pending ? ['deal_id' => (int) $pending['deal_id']] : null;
    }

    /**
     * The agenda entries this message numbered, waiting for one of them.
     *
     * @return array{entries: array<int, int>}|null
     */
    public function pendingCompletion(): ?array
    {
        $pending = $this->pendingOffer(self::OFFER_COMPLETION);

        return $pending ? ['entries' => $pending['entries'] ?? []] : null;
    }

    /**
     * The last thing this salesperson was asked.
     *
     * Only the newest outbound message is consulted, and that is the point: an
     * offer the person answered with a sentence instead of a number — or with
     * anything other than a yes or a no — is an offer they walked away from,
     * and the reply to that sentence is now the newest row.
     *
     * **No `whereNotNull('metadata')` here**, and that omission is the whole
     * correctness of the paragraph above. Most replies carry no metadata at all
     * — a stale-customer list, a help menu, an error — so filtering them out
     * meant "the newest row" was really "the newest row that happened to carry
     * something", and an offer answered with one of those survived it. The
     * salesperson could then be shown a numbered list, ask something else
     * entirely, and have a bare "2" ten seconds later act on the list they had
     * moved on from. `pendingOffer()` reads a null metadata as no offer, which
     * is what makes dropping the filter safe as well as correct.
     */
    public static function lastOfferFor(User $user): ?self
    {
        return static::where('user_id', $user->id)
            ->where('direction', 'out')
            ->latest('id')
            ->first();
    }

    public static function lastPendingChoiceFor(User $user): ?self
    {
        $last = static::lastOfferFor($user);

        return $last?->pendingChoice() ? $last : null;
    }

    public static function lastPendingWriteFor(User $user): ?self
    {
        $last = static::lastOfferFor($user);

        return $last?->pendingWrite() ? $last : null;
    }

    /**
     * Same rule as the write above, and the same reason for reading only the
     * newest row: a question somebody answered with something else is a
     * question they walked away from.
     */
    public static function lastPendingClosingFor(User $user): ?self
    {
        $last = static::lastOfferFor($user);

        return $last?->pendingClosing() ? $last : null;
    }

    public static function lastPendingDealValueFor(User $user): ?self
    {
        $last = static::lastOfferFor($user);

        return $last?->pendingDealValue() ? $last : null;
    }

    public static function lastPendingCompletionFor(User $user): ?self
    {
        $last = static::lastOfferFor($user);

        return $last?->pendingCompletion() ? $last : null;
    }

    /**
     * Who this message was about, while that is still the current subject.
     *
     * The counterpart to `pendingChoice()`, and the same shape for the same
     * reason: it is a claim that expires. "e o telefone?" ten seconds after a
     * briefing is a follow-up; the same words tomorrow morning are a new
     * question about somebody else entirely, and answering them with
     * yesterday's customer is the kind of confident wrong answer that costs
     * trust in a channel like this.
     *
     * @return array{intent: string, customer_id: int}|null
     */
    public function subject(): ?array
    {
        $last = $this->metadata['last'] ?? null;

        if (! $last || blank($last['expires_at'] ?? null)) {
            return null;
        }

        return now()->lt($last['expires_at'])
            ? ['intent' => $last['intent'], 'customer_id' => $last['customer_id']]
            : null;
    }

    /**
     * The customer this thread has been about lately.
     *
     * Unlike a pending choice, this looks back over the last few replies rather
     * than only the newest. A subject is not consumed by being answered — it is
     * simply what the conversation is about — and one "quem está parado?" in the
     * middle should not erase who the salesperson has been discussing. The TTL
     * inside `subject()` is what bounds it; the window here only decides how
     * many unrelated replies it survives.
     *
     * @return array{intent: string, customer_id: int}|null
     */
    public static function lastSubjectFor(User $user): ?array
    {
        return static::where('user_id', $user->id)
            ->where('direction', 'out')
            ->whereNotNull('metadata')
            ->latest('id')
            ->limit(self::SUBJECT_LOOKBACK)
            ->get()
            ->reduce(fn (?array $found, self $message) => $found ?? $message->subject());
    }

    /**
     * The record this reply created, while `desfazer` can still take it back.
     *
     * `undone` is what stops the same write being undone twice — the second
     * `desfazer` would otherwise find the same row, fail to delete anything
     * that is still there, and report success. Marked on the message rather
     * than inferred from the record's absence, because a record deleted from
     * the *screen* in the meantime is not something this channel undid.
     *
     * @return array{type: string, id: int, message_id: int}|null
     */
    public function write(): ?array
    {
        $wrote = $this->metadata['wrote'] ?? null;

        if (! $wrote || ($wrote['undone'] ?? false) || blank($wrote['expires_at'] ?? null)) {
            return null;
        }

        return now()->lt($wrote['expires_at'])
            ? ['type' => $wrote['type'], 'id' => (int) $wrote['id'], 'message_id' => $this->id]
            : null;
    }

    /**
     * The last thing the assistant wrote for this salesperson.
     *
     * Looks back over the same few replies `lastSubjectFor()` does, and for the
     * same reason: a write is not consumed by the conversation moving on. Being
     * told "✅ tarefa criada" and answering "obrigado" must not put the undo out
     * of reach — the TTL inside `write()` is what bounds it.
     *
     * @return array{type: string, id: int, message_id: int}|null
     */
    public static function lastWriteFor(User $user): ?array
    {
        return static::where('user_id', $user->id)
            ->where('direction', 'out')
            ->whereNotNull('metadata')
            ->latest('id')
            ->limit(self::SUBJECT_LOOKBACK)
            ->get()
            ->reduce(fn (?array $found, self $message) => $found ?? $message->write());
    }

    public function markWriteUndone(): void
    {
        $metadata = $this->metadata ?? [];
        $metadata['wrote']['undone'] = true;

        $this->update(['metadata' => $metadata]);
    }
}
