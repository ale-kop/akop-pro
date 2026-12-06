<?php

namespace App\Models;

use App\Enums\InteractionType;
use App\Enums\MessageStatus;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

class Interaction extends Model implements HasMedia
{
    use BelongsToOrganization, InteractsWithMedia, SoftDeletes;

    /**
     * The file a WhatsApp message carried — a photo, a proposal, a receipt.
     *
     * `InteractsWithMedia` directly rather than through `HasAvatar`: this is not
     * an identity image and shares none of that concern's shape. No `singleFile()`
     * — one message carries one attachment, so there is nothing to replace, and
     * a collection that silently deletes the previous row is the wrong default
     * for something that is a record of what was said.
     */
    public const ATTACHMENTS = 'whatsapp_attachments';

    /**
     * Written from the customer's own screen.
     */
    public const SOURCE_MANUAL = 'manual';

    /**
     * Dictated to the WhatsApp assistant.
     */
    public const SOURCE_ASSISTANT = 'assistant';

    /**
     * Received by the direct connection, the linked-device channel: a real WhatsApp message
     * that did not go through Meta. Not a row a person wrote, so
     * `loggedByHand()` leaves it alone, and not one Meta carried, so
     * `MessageLog` leaves it out.
     */
    public const SOURCE_LINKED_DEVICE = 'linked_device';

    /**
     * What a WhatsApp message shows in place of its words to anybody who is not
     * the person it is attributed to. See `textVisibleTo()`.
     */
    public const PRIVATE_TEXT = 'Conteúdo da mensagem privado.';

    protected $fillable = [
        'organization_id',
        'customer_id',
        'deal_id',
        'user_id',
        'type',
        'content',
        'summary',
        'occurred_at',
        'metadata',
        'dedup_key',
    ];

    protected function casts(): array
    {
        return [
            'type' => InteractionType::class,
            'occurred_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * An outgoing message — the delivery receipt only makes sense on those.
     */
    public function outbound(): bool
    {
        return ($this->metadata['direction'] ?? null) === 'out';
    }

    /**
     * An incoming message. Not simply `! outbound()` — a note, call or
     * meeting has no `direction` at all and is neither in nor out.
     */
    public function inbound(): bool
    {
        return ($this->metadata['direction'] ?? null) === 'in';
    }

    /**
     * No conversions, deliberately.
     *
     * Every other collection in the app holds a file its own account holder
     * uploaded; this one holds whatever a stranger sent to a WhatsApp number.
     * Generating a thumbnail means running an image processor over those bytes,
     * and a decompression bomb costs a worker rather than a pixel. WhatsApp has
     * already recompressed anything it delivers, so the original is small
     * enough to render directly and the timeline constrains it in CSS.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ATTACHMENTS);
    }

    /**
     * The file this message carried, if it had one and it survived the fetch.
     */
    public function attachment(): ?SpatieMedia
    {
        return $this->getFirstMedia(self::ATTACHMENTS);
    }

    /**
     * Whether the attachment is something a browser can safely render in place.
     *
     * The timeline asks before drawing an `<img>`: a document gets a download
     * link instead, and anything whose type we did not recognise never reached
     * storage at all.
     */
    public function attachmentIsImage(): bool
    {
        return str_starts_with((string) $this->attachment()?->mime_type, 'image/');
    }

    /**
     * How far `StoreWhatsAppAttachment` got: pending, processing, done, or one
     * of the ways it legitimately gives up — `skipped` (no media id or no live
     * token), `rejected` (a type we refuse to store) and `failed`.
     */
    public function attachmentStatus(): ?string
    {
        return $this->metadata['attachment']['status'] ?? null;
    }

    /**
     * The name the sender's phone gave the file. Documents carry one; photos
     * usually do not.
     */
    public function attachmentName(): ?string
    {
        return $this->metadata['media']['filename'] ?? null;
    }

    /**
     * A voice note or an audio file the customer sent.
     *
     * Worth asking even after the transcript has replaced the marker in
     * `content`: the timeline still has to say the words on screen were spoken
     * rather than typed, and read by a machine rather than by us.
     */
    public function isAudio(): bool
    {
        return ($this->metadata['type'] ?? null) === 'audio';
    }

    /**
     * How far `TranscribeWhatsAppAudio` got: pending, processing, done, or one
     * of the three ways it legitimately gives up — `empty` (silence),
     * `skipped` (no media id or no live token) and `failed`.
     *
     * Null on everything that is not an audio message, and on audio recorded
     * before this existed.
     */
    public function transcriptionStatus(): ?string
    {
        return $this->metadata['transcription']['status'] ?? null;
    }

    public function awaitingTranscription(): bool
    {
        return in_array($this->transcriptionStatus(), ['pending', 'processing'], true);
    }

    /**
     * Delivery state, once the webhook has brought some `statuses`.
     *
     * Null carries two meanings the UI treats the same way: an interaction that
     * is not a message (note, call) and a sent message whose receipt has not
     * arrived yet. In both cases there is nothing to show.
     */
    public function deliveryStatus(): ?MessageStatus
    {
        return MessageStatus::tryFromValue($this->metadata['wa_status'] ?? null);
    }

    public function deliveryStatusAt(): ?Carbon
    {
        $at = $this->metadata['wa_status_at'] ?? null;

        return $at ? Carbon::parse($at) : null;
    }

    /**
     * Why Meta refused it — what turns "failed" into something actionable
     * ("24h window closed" calls for a template; "invalid number" calls for
     * fixing the record).
     */
    public function deliveryError(): ?string
    {
        return $this->metadata['wa_error'] ?? null;
    }

    /**
     * Whether a person put this row here, rather than the webhook.
     *
     * Three places ask, and they have to agree: the timeline decides whether to
     * offer a delete button, `InteractionController::destroy()` enforces it, and
     * `desfazer` refuses to touch anything else. A message a customer actually
     * sent is a record of what was said — deleting it would leave the history
     * disagreeing with the conversation it was imported from, and would do it
     * silently.
     */
    public function loggedByHand(): bool
    {
        return in_array(
            $this->metadata['source'] ?? null,
            [self::SOURCE_MANUAL, self::SOURCE_ASSISTANT],
            true,
        );
    }

    /**
     * Whether this person may read the words of this row.
     *
     * A WhatsApp message's text belongs to the person it is attributed to and to
     * nobody else (README, "A message's words are its line owner's") — not the
     * administrator, not the customer's assignee, not a support visit. The
     * comparison is with the signed-in identity, and a support visit keeps the
     * agent signed in as themselves, so it needs no branch of its own.
     *
     * `user_id` can carry this only because every way of writing it ends at a
     * handset its holder proved: the number's owner (set by connecting or
     * pairing that handset) or the direct-connection device's. No owner matches nobody.
     *
     * The background readers follow the same rule with the customer's seller
     * in the viewer's place ({@see scopeOnTheSellersLine()}): what the model
     * reads about a customer is what that seller may read (owner's decision,
     * 2026-11-10). One number is one customer, and it can write to two sellers'
     * lines; read whole, the other seller's conversation would come back as
     * this customer's summary, tasks and events.
     *
     * Everything a person logged (a note, a call) stays as visible as it was.
     */
    public function textVisibleTo(?User $viewer): bool
    {
        if ($this->type !== InteractionType::WhatsApp) {
            return true;
        }

        return $this->user_id !== null && $this->user_id === $viewer?->getKey();
    }

    /**
     * `textVisibleTo()` as SQL, for the one reader that matches on the words
     * rather than showing them: a search. A row returned because its hidden
     * text contains the term tells the searcher what that text says, so the
     * search may only look inside what the viewer could already read.
     *
     * The timeline lists only these rows (owner's decision, 2026-11-10): a
     * message on another seller's line is not shown as a row with its words
     * withheld, it is not shown.
     */
    public function scopeWhereTextVisibleTo(Builder $query, ?User $viewer): void
    {
        $query->readableBy($viewer?->getKey());
    }

    /**
     * The one predicate behind both scopes above and below: every row a person
     * logged, and the WhatsApp messages attributed to this person. Null reads
     * the logged rows only.
     */
    public function scopeReadableBy(Builder $query, ?int $userId): void
    {
        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('type'), '!=', InteractionType::WhatsApp->value)
            ->when($userId, fn (Builder $query) => $query->orWhere($query->qualifyColumn('user_id'), $userId)));
    }

    /**
     * What anything derived about a customer may read: the records, and the
     * messages on the line of the customer's own seller (`assigned_to`).
     *
     * Every model input reads through this — the dossier (recommendation,
     * the assistant's answers), the scan (tasks, promises,
     * events, highlights, the deal), the conversation summary — so another
     * seller's conversation with the same number is in none of them. A
     * customer with nobody assigned is read from its records alone.
     */
    public function scopeOnTheSellersLine(Builder $query, Customer $customer): void
    {
        $query->readableBy($customer->assigned_to);
    }

    /**
     * {@see scopeOnTheSellersLine()} where there is no customer in hand: each
     * message is checked against its own customer's seller. For a query on
     * customers (`whereHas('interactions', …)`), an eager-loaded relation
     * (`Customer::latestInteraction()`) and a subquery of customer ids alike,
     * because it reads nothing but the message's own row and its customer.
     */
    public function scopeOnItsSellersLine(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('interactions.type', '!=', InteractionType::WhatsApp->value)
            ->orWhereExists(fn ($seller) => $seller
                ->selectRaw('1')
                ->from('customers as line_customer')
                ->whereColumn('line_customer.id', 'interactions.customer_id')
                ->whereColumn('line_customer.assigned_to', 'interactions.user_id')));
    }

    /**
     * Messages Meta refused. It is an input to the silence alert: not
     * delivered is a different signal from delivered and unread.
     */
    public function scopeFailed(Builder $query): void
    {
        $query->where('metadata->wa_status', MessageStatus::Failed->value);
    }

    /**
     * The message's own customer, a colleague thread included: whoever reached
     * the message was already allowed to, and a `with('customer')` that came back
     * null for a thread would break every screen that names it. Readers that
     * list messages for a person constrain the customer to that person
     * (`Customer::visibleTo()`, `assigned_to`), never this relation.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScope(Customer::THREADS_SCOPE);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Nullable: general relationship contact with no specific deal attached
     * (a WhatsApp message that isn't about any particular ask) legitimately
     * has none.
     */
    public function context(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }
}
