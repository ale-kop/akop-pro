<?php

namespace App\Actions\WhatsApp;

use App\Enums\InteractionType;
use App\Enums\MessageStatus;
use App\Jobs\AnalyzeConversationHistory;
use App\Jobs\NotifyFailedMessage;
use App\Jobs\StoreWhatsAppAttachment;
use App\Jobs\TranscribeWhatsAppAudio;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\Support\WhatsApp\MessageFingerprint;
use App\Support\WhatsApp\PhoneNumber;
use App\Support\WhatsApp\ReservedNumbers;
use App\Support\WhatsApp\SenderData;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Translates Meta's webhook payload into Customers and Interactions.
 *
 * Coexistence fields (see the runbook): "messages" carries what the customer
 * wrote, "smb_message_echoes" mirrors what the salesperson sent from the phone
 * app, and "smb_app_state_sync" carries contacts created/changed in the address
 * book.
 *
 * The webhook subscription is per WABA, so a single entry can carry events from
 * several numbers — from several salespeople. What says whose conversation it is
 * is `value.metadata.phone_number_id`, resolved to a `whatsapp_numbers` row on
 * each change.
 */
class RecordWhatsAppEvent
{
    private ?int $fallbackUserId = null;

    /**
     * Customers touched by a new Interaction in the entry currently being
     * processed — what queueConversationInsightRegeneration() reads. Reset
     * per entry, not per payload: each entry has already resolved its own
     * tenant by the time it is processed (see account()).
     *
     * @var array<int, Customer>
     */
    private array $touchedCustomers = [];

    /**
     * Interaction ids that just went from "on its way" to `failed` in the entry
     * being processed — collected the same way and for the same reason as
     * `$touchedCustomers`: one message per burst instead of one per receipt.
     *
     * @var array<int, int>
     */
    private array $failedInteractionIds = [];

    public function __construct(private readonly ResolveWhatsAppCustomer $resolveCustomer) {}

    public function handle(array $payload): void
    {
        try {
            foreach ($payload['entry'] ?? [] as $entry) {
                $account = $this->account($entry['id'] ?? null);

                if (! $account) {
                    continue;
                }

                $this->fallbackUserId = null;
                $this->touchedCustomers = [];
                $this->failedInteractionIds = [];

                foreach ($entry['changes'] ?? [] as $change) {
                    $value = $change['value'] ?? [];
                    $number = $this->number($account, $value);

                    // Any change addressed to this number is a sign of life —
                    // it is what CheckWhatsAppTokens reads to catch the
                    // connection dropping with no token expiry involved.
                    $number?->touchLastEvent();

                    match ($change['field'] ?? '') {
                        // The same field carries what the customer wrote and
                        // the receipts for what we sent — never both in the
                        // same change, but there is only one field.
                        'messages' => $this->recordMessagesAndStatuses($account, $number, $value),
                        'smb_message_echoes' => $this->recordEchoes($account, $number, $value),
                        'smb_app_state_sync' => $this->syncContacts($account, $number, $value),
                        'history' => $this->recordHistory($account, $number, $value),
                        default => null,
                    };
                }

                $this->queueConversationInsightRegeneration();
                $this->queueFailedMessageNotices();
            }
        } finally {
            // The worker is long-lived and reuses the connection: the next job
            // must not inherit this one's tenant.
            Tenancy::forget();
        }
    }

    /**
     * The conversation-insight panel has no manual "Gerar" button (see
     * CLAUDE.md's AJAX/updatable-slots note on this feature) — this is what
     * keeps it warm instead: every customer who got at least one new message
     * in this entry gets a rolling re-read queued, deduplicated against one
     * already in flight by AnalyzeConversationHistory::queueFor.
     */
    private function queueConversationInsightRegeneration(): void
    {
        foreach ($this->touchedCustomers as $customer) {
            AnalyzeConversationHistory::queueFor($customer);
        }
    }

    /**
     * Warns the salesperson about messages that did not arrive.
     *
     * Dispatched instead of sent here: the webhook has to answer Meta within
     * seconds, and this ends in a Graph call of its own. `NotifySeller` holds
     * the per-hour throttle, so a hundred receipts failing at once still cost
     * the salesperson one message.
     */
    private function queueFailedMessageNotices(): void
    {
        foreach ($this->failedInteractionIds as $interactionId) {
            NotifyFailedMessage::dispatch(Tenancy::current()->id, $interactionId);
        }
    }

    /**
     * Resolves the WABA and enters its tenant.
     *
     * The webhook arrives with no organization, so neither the global scope nor
     * RLS has any way to know whose event it is. The organization comes from
     * WhatsappAccount::organizationIdForWaba() — which exposes only the id — and
     * the account itself is already read inside the tenant, under the policy.
     */
    private function account(?string $wabaId): ?WhatsappAccount
    {
        if (blank($wabaId)) {
            return null;
        }

        // Jobs run outside a request: without this the global scope neither
        // filters nor fills organization_id, and RLS blocks the write. By id,
        // because `organizations` is under RLS too.
        Tenancy::useId(WhatsappAccount::organizationIdForWaba($wabaId));

        if (! Tenancy::current()) {
            Tenancy::forget();

            return null;
        }

        // Explicit eager load: a single-row fetch does not arm strict mode.
        return WhatsappAccount::with('organization')
            ->where('waba_id', $wabaId)
            ->first();
    }

    /**
     * The WABA number the event came through.
     *
     * Meta can add a number to the WABA after the connection, and the webhook is
     * the first news we get of it — hence the lazy, ownerless creation: the
     * conversation stays traceable by number from the first message, and the
     * assignment to a salesperson happens later.
     */
    private function number(WhatsappAccount $account, array $value): ?WhatsappNumber
    {
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

        if (blank($phoneNumberId)) {
            return null;
        }

        $number = WhatsappNumber::firstWhere('phone_number_id', $phoneNumberId);

        if ($number) {
            $displayPhoneNumber = $value['metadata']['display_phone_number'] ?? null;

            // A row created below, from a payload that carried no display
            // number, was written once and never revisited — so it stayed null
            // for good. `ReservedNumbers` compares against that column to
            // recognize another number of the organization itself, and a null
            // matches nothing: the organization's own line would be filed as a
            // customer. Every later event carries the metadata, so the first
            // one that does closes the gap.
            if (blank($number->display_phone_number) && filled($displayPhoneNumber)) {
                $number->update(['display_phone_number' => $displayPhoneNumber]);
            }

            return $number;
        }

        // It already belongs to another organization: creating it here would
        // blow the global unique. It is not ours — the event proceeds with no
        // number assigned.
        if (WhatsappNumber::organizationIdForPhoneNumber($phoneNumberId)) {
            return null;
        }

        $number = new WhatsappNumber([
            'whatsapp_account_id' => $account->id,
            'phone_number_id' => $phoneNumberId,
            'display_phone_number' => $value['metadata']['display_phone_number'] ?? null,
        ]);

        // Whoever's login handset it is, and nobody otherwise — never the
        // WABA's connector, for the reason `ConnectWhatsappAccount::syncNumbers()`
        // gives. Without a display number there is nothing to match yet; the
        // holder claims the line when they pair (`PairSellerNumber::bind()`).
        $number->user_id = $number->handsetHolder()?->getKey();
        $number->save();

        return $number;
    }

    private function recordMessagesAndStatuses(WhatsappAccount $account, ?WhatsappNumber $number, array $value): void
    {
        $this->recordMessages($account, $number, $value);
        $this->recordStatuses($value);
    }

    /**
     * One message's write, on its own. Meta got its 200 before this ran, so a
     * payload that fails is not sent again: a message the database refuses would
     * take every one after it, for good.
     */
    private function write(WhatsappAccount $account, Closure $write): mixed
    {
        return SenderData::write($write, "WhatsApp account {$account->id}");
    }

    /**
     * Messages received from the customer.
     */
    private function recordMessages(WhatsappAccount $account, ?WhatsappNumber $number, array $value): void
    {
        $names = $this->contactNames($value['contacts'] ?? []);

        foreach ($value['messages'] ?? [] as $message) {
            $from = $message['from'] ?? null;

            if (blank($from)) {
                continue;
            }

            $this->write($account, function () use ($account, $number, $message, $from, $names) {
                $customer = $this->customer($account, $number, $from, $names[$from] ?? null);

                // Null is the assistant answering a command, echoed onto the
                // salesperson's own WABA. Their conversation with the bot is not
                // a customer conversation and has nothing to log against.
                if ($customer) {
                    $this->interaction($number, $customer, $message, 'in');
                }
            });
        }
    }

    /**
     * Echo of the messages sent from the WhatsApp Business app on the phone.
     */
    private function recordEchoes(WhatsappAccount $account, ?WhatsappNumber $number, array $value): void
    {
        foreach ($value['message_echoes'] ?? [] as $message) {
            $to = $message['to'] ?? null;

            if (blank($to)) {
                continue;
            }

            $this->write($account, function () use ($account, $number, $message, $to) {
                $customer = $this->customer($account, $number, $to);

                // Null is a salesperson typing a command to AKOP Pro from the
                // phone app.
                if ($customer) {
                    $this->interaction($number, $customer, $message, 'out');
                }
            });
        }
    }

    /**
     * Receipts for outgoing messages: sent → delivered → read, or failed.
     *
     * Without this a message refused by Meta (24h window closed, invalid number,
     * expired token) sits in the timeline looking exactly like a delivered one —
     * the salesperson thinks they replied and the customer never received it. It
     * is also an input to the silence alert: delivered and unread is a different
     * signal from not delivered.
     */
    private function recordStatuses(array $value): void
    {
        foreach ($value['statuses'] ?? [] as $status) {
            $messageId = $status['id'] ?? null;
            $state = $status['status'] ?? null;

            if (blank($messageId) || blank($state)) {
                continue;
            }

            $interaction = Interaction::firstWhere('metadata->wa_message_id', $messageId);

            // The receipt can arrive before the message echo — Meta redelivers
            // whatever does not get a 200, so the next attempt finds it again.
            if (! $interaction) {
                continue;
            }

            $metadata = $interaction->metadata ?? [];

            // Webhook delivery order is not guaranteed: a late 'sent' must not
            // erase a 'read' that already arrived.
            if ($this->statusRank($state) <= $this->statusRank($metadata['wa_status'] ?? null)) {
                continue;
            }

            // A state Meta invents later still goes into the metadata (rank
            // treats it as 0), but it does not become a badge in the timeline.

            $interaction->update([
                'metadata' => [
                    ...$metadata,
                    'wa_status' => $state,
                    'wa_status_at' => now()->toIso8601String(),
                    'wa_error' => $status['errors'][0]['title'] ?? $status['errors'][0]['message'] ?? null,
                ],
            ]);

            // Collected only inside the rank guard above, so this fires on the
            // transition into `failed` and not on Meta redelivering the same
            // receipt — the rank comparison has already rejected the repeat by
            // the time execution reaches here. Keyed by id so several receipts
            // for one message in a single entry still warn once.
            if (MessageStatus::tryFromValue($state) === MessageStatus::Failed) {
                $this->failedInteractionIds[$interaction->id] = $interaction->id;
            }
        }
    }

    /**
     * The scale lives in the enum: whoever writes here and whoever reads in the
     * timeline have to agree on what counts as "further along". An unknown state
     * is worth 0 and therefore never replaces a known one.
     */
    private function statusRank(?string $status): int
    {
        return MessageStatus::tryFromValue($status)?->rank() ?? 0;
    }

    /**
     * History from the phone app, imported exactly once after the Coexistence
     * onboarding (SMB App Data API, `sync_type: history`).
     *
     * It differs from the echo in three ways that change the parsing:
     *
     * - It comes in chunks (`history[].metadata.chunk_order`), each with several
     *   threads. The same chunk can be redelivered — the deduplication by
     *   `wa_message_id` in interaction() is what holds that.
     * - It carries neither `contacts` nor `from_me`: what identifies the customer
     *   is the thread id, and the direction comes from comparing `from` with the
     *   business number.
     * - The status arrives already resolved in `history_context.status`, with no
     *   later receipt — it is now or never.
     */
    private function recordHistory(WhatsappAccount $account, ?WhatsappNumber $number, array $value): void
    {
        $businessNumber = $this->normalize($value['metadata']['display_phone_number'] ?? '');

        foreach ($value['history'] ?? [] as $chunk) {
            foreach ($chunk['threads'] ?? [] as $thread) {
                // The thread id is the customer's phone. Without it there is
                // nobody to hang the conversation on.
                if (blank($thread['id'] ?? null)) {
                    continue;
                }

                $customer = $this->write($account, fn () => $this->customer($account, $number, $thread['id']));

                // The whole thread with the assistant, skipped as a unit — this
                // is the import that pulled the salesperson's conversation with
                // the bot into their own pipeline as a customer's history.
                if (! $customer) {
                    continue;
                }

                foreach ($thread['messages'] ?? [] as $message) {
                    // Business number missing from the metadata: treating
                    // everything as inbound would invert the salesperson's
                    // timeline. Better to skip the chunk and let Meta redeliver.
                    if (blank($businessNumber)) {
                        continue;
                    }

                    $this->write($account, fn () => $this->interaction(
                        $number,
                        $customer,
                        $message,
                        $this->normalize($message['from'] ?? '') === $businessNumber ? 'out' : 'in',
                        $message['history_context']['status'] ?? null,
                        // An import is thousands of messages at once, and their
                        // media ids are usually already past Meta's seven-day
                        // window. The marker still says what the message was.
                        fetchAttachments: false,
                    ));
                }
            }
        }
    }

    /**
     * Contacts created or updated in the phone's address book.
     */
    private function syncContacts(WhatsappAccount $account, ?WhatsappNumber $number, array $value): void
    {
        foreach ($value['state_sync'] ?? [] as $state) {
            if (($state['type'] ?? null) !== 'contact') {
                continue;
            }

            // The field is not only the initial address-book sync: Meta pushes
            // one of these whenever a contact is added, edited or removed on the
            // phone, and `action` is what separates them. A removal is not news
            // about a customer — the conversation stays and so does the record;
            // treating it like an addition would re-create or rename exactly
            // what the salesperson just erased. Absent means the payload is the
            // initial sync, which is all additions.
            if (($state['action'] ?? 'add') === 'remove') {
                continue;
            }

            $phone = $state['contact']['phone_number'] ?? null;

            if (blank($phone)) {
                continue;
            }

            $this->write($account, fn () => $this->customer($account, $number, $phone, $state['contact']['full_name'] ?? null));
        }
    }

    /**
     * The counterpart of a conversation, as a Customer — unless the counterpart
     * is us. The resolution itself is `ResolveWhatsAppCustomer`'s, shared with
     * The direct connection so both channels answer "who is this number" identically; what
     * stays here is which seller a new customer belongs to, which only the
     * WABA number knows.
     */
    private function customer(
        WhatsappAccount $account,
        ?WhatsappNumber $number,
        string $phone,
        ?string $name = null,
    ): ?Customer {
        // The fallback names a customer's seller and never a thread's owner:
        // the organization's oldest user is not in a colleague conversation.
        $ownerId = $this->userId($account, $number);

        return $this->resolveCustomer->handle(
            $phone,
            $name,
            $ownerId,
            fn () => $ownerId ?? $this->fallbackUserId($account),
        );
    }

    /**
     * `user_id` is the salesperson who owns the number the message came
     * through — receiving ('in') or replying from the phone app ('out'). It is
     * what makes the timeline readable when several salespeople share the same
     * WABA, and what decides who reads the message's words.
     *
     * `wa_phone_number_id` stays in the metadata so the conversation can be
     * traced by number even if the `whatsapp_numbers` row is removed later.
     *
     * `$status` only arrives through the history, where the delivery state comes
     * with the message instead of in a separate receipt.
     */
    private function interaction(
        ?WhatsappNumber $number,
        Customer $customer,
        array $message,
        string $direction,
        ?string $status = null,
        bool $fetchAttachments = true,
    ): void {
        $messageId = $message['id'] ?? null;

        // Meta redelivers the event when it gets no 200 — this avoids duplicates.
        if ($messageId && Interaction::where('metadata->wa_message_id', $messageId)->exists()) {
            return;
        }

        // The timezone is not optional here. Meta sends a Unix timestamp,
        // and createFromTimestamp() ignores config('app.timezone') and
        // builds it in UTC — unlike now(). Saved into a naive `timestamp`
        // column, that UTC clock value is read back as America/Sao_Paulo,
        // so every message in the timeline showed up 3 hours in the future.
        // Same trap as ConnectWhatsappAccount::tokenExpiresAt().
        $occurredAt = isset($message['timestamp'])
            ? Carbon::createFromTimestamp((int) $message['timestamp'], config('app.timezone'))
            : now();

        $key = $this->dedupKey($customer, $message, $direction, $occurredAt);

        $attributes = [
            'customer_id' => $customer->id,
            // The line's owner and nobody else — not the connector fallback the
            // customer gets. `user_id` here decides who reads the words
            // (`Interaction::textVisibleTo()`), and the connector of a WABA that
            // carries other people's lines does not hold them. A line with no
            // owner writes a message nobody reads, which is the safe way round.
            'user_id' => $number?->user_id,
            'type' => InteractionType::WhatsApp,
            'content' => $this->content($message),
            'occurred_at' => $occurredAt,
            'metadata' => [
                'wa_message_id' => $messageId,
                'wa_phone_number_id' => $number?->phone_number_id,
                'direction' => $direction,
                'type' => $message['type'] ?? null,
                // The history sends the state in upper case ("READ"); the live
                // receipt, in lower case. The enum and the timeline speak lower
                // case — storing a raw "READ" would render a blank badge.
                ...($status ? ['wa_status' => Str::lower($status)] : []),
                ...$this->mediaMetadata($message),
            ],
        ];

        $interaction = $this->createClaimed($attributes, $key);

        if (! $interaction) {
            return;
        }

        $this->queueMediaFetch($interaction, $fetchAttachments);

        $this->touchedCustomers[$customer->id] = $customer;
    }

    /**
     * The cross-channel key of a message, when it has one — plain text only.
     * See `MessageFingerprint` for why nothing else is keyed.
     */
    private function dedupKey(Customer $customer, array $message, string $direction, Carbon $at): ?string
    {
        if (($message['type'] ?? null) !== 'text') {
            return null;
        }

        return MessageFingerprint::content($customer->id, $direction, $at, 'text', $message['text']['body'] ?? '');
    }

    /**
     * Inserts the message, holding its cross-channel key when it has one.
     *
     * The unique index on the key is what refuses a second writer. A key held
     * by another row is a different message with the same words in the same
     * second; it is written without a key rather than dropped.
     */
    private function createClaimed(
        array $attributes,
        ?string $key,
    ): ?Interaction {
        if (! $key) {
            return Interaction::create($attributes);
        }

        try {
            // A nested transaction is a savepoint: without one, PostgreSQL
            // aborts whatever transaction the caller is in on the violation.
            return DB::transaction(fn () => Interaction::create([...$attributes, 'dedup_key' => $key]));
        } catch (UniqueConstraintViolationException) {
            return Interaction::create($attributes);
        }
    }

    /**
     * A nested value, or null when it is missing or blank.
     *
     * `?? null` alone is not enough here: Meta sends `caption` as an empty
     * string when there is none, and an empty caption would replace the marker
     * with a blank line in the timeline and an empty turn in every prompt.
     */
    private function filled(array $message, string $type, string $key): ?string
    {
        $value = trim((string) ($message[$type][$key] ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * The attachment types whose bytes are worth keeping.
     *
     * Audio because its content *is* conversation — the transcript replaces the
     * marker and every analysis in the app reads it. Image and document because
     * of what people actually send a salesperson: the proposal, the contract,
     * the price list, the photo of the part. A sticker carries no business
     * content, and a video costs a great deal of disk to say very little, so
     * both keep their marker and nothing else.
     */
    private const FETCHED_TYPES = ['audio', 'image', 'document'];

    /**
     * What the follow-up job will need to fetch the file with.
     *
     * The `media_id` is worth storing even though it decays: Meta stops
     * resolving a webhook's id after 7 days, so this is a record of what the
     * message was, not a handle that stays usable. The job runs within seconds
     * of the webhook, which is the only window that matters — and it is the
     * reason none of this can be deferred to a decision made later.
     *
     * @return array<string, mixed>
     */
    private function mediaMetadata(array $message): array
    {
        $type = $message['type'] ?? null;

        if (! in_array($type, self::FETCHED_TYPES, true) || blank($message[$type]['id'] ?? null)) {
            return [];
        }

        $media = [
            'id' => $message[$type]['id'],
            'mime' => $message[$type]['mime_type'] ?? null,
        ];

        if ($type === 'audio') {
            return [
                // Meta's own distinction: true is a recorded voice note, false
                // an audio file the person attached. Both get transcribed —
                // only the timeline tells them apart.
                'media' => [...$media, 'voice' => (bool) ($message['audio']['voice'] ?? false)],
                'transcription' => ['status' => 'pending'],
            ];
        }

        return [
            // The sender's phone chose this name, so it is treated as text and
            // never as a path — see `StoreWhatsAppAttachment`.
            'media' => [...$media, 'filename' => $message[$type]['filename'] ?? null],
            'attachment' => ['status' => 'pending'],
        ];
    }

    /**
     * Never inline in the webhook: Meta expects its 200 within a few seconds,
     * and a download does not fit in that budget.
     *
     * Keyed on the message type rather than on the presence of a media id,
     * which is the trap this used to sit one step away from: images now carry a
     * media id too, and a check for the id alone would send every photo to the
     * transcription service.
     *
     * `$fetch` is false for imported history. Those messages carry ids that are
     * usually already past Meta's seven-day window, and an import is thousands
     * of messages at once — the metadata is still recorded, so the timeline says
     * what the message was, but nothing is downloaded.
     */
    private function queueMediaFetch(Interaction $interaction, bool $fetch): void
    {
        if (! $fetch || blank($interaction->metadata['media']['id'] ?? null)) {
            return;
        }

        match ($interaction->metadata['type'] ?? null) {
            'audio' => TranscribeWhatsAppAudio::dispatch($interaction->organization_id, $interaction->id),
            'image', 'document' => StoreWhatsAppAttachment::dispatch($interaction->organization_id, $interaction->id),
            default => null,
        };
    }

    /**
     * Who a new customer on this line is assigned to: the number's owner and,
     * failing that, whoever connected the WABA.
     *
     * Only the customer, never a message. Assignment is a routing hint on a
     * record the whole organization sees; a message's `user_id` decides who reads
     * its words, so it takes the line's owner alone (see `interaction()`).
     *
     * No fallback beyond that, on purpose: attributing the conversation to "the
     * organization's first user" when the link was lost (both user_id columns are
     * nullOnDelete) would be worse than leaving it blank.
     */
    private function userId(WhatsappAccount $account, ?WhatsappNumber $number): ?int
    {
        return $number?->user_id ?? $account->user_id;
    }

    /**
     * Attachments arrive as a `media_id` and nothing else — this records the
     * type so the timeline is not empty.
     *
     * Audio is the exception, and only eventually: the marker below is what the
     * interaction is created with, and `TranscribeWhatsAppAudio` overwrites it
     * with the transcript once the file has been fetched and read.
     */
    private function content(array $message): string
    {
        return match ($message['type'] ?? null) {
            'text' => $message['text']['body'] ?? '',
            'button' => $message['button']['text'] ?? '[botão]',
            'interactive' => $message['interactive']['list_reply']['title']
                ?? $message['interactive']['button_reply']['title']
                ?? '[resposta interativa]',
            'reaction' => $message['reaction']['emoji'] ?? '[reação]',
            // The caption is text the person typed, and dropping it for a
            // marker threw away the only words the message actually had. For a
            // document the file name does the same job and more: it is what
            // somebody searching the timeline months later types.
            'image' => $this->filled($message, 'image', 'caption') ?? '[imagem]',
            'video' => $this->filled($message, 'video', 'caption') ?? '[vídeo]',
            'audio' => '[áudio]',
            'document' => trim(implode(' — ', array_filter([
                $this->filled($message, 'document', 'filename') ?? '[documento]',
                $this->filled($message, 'document', 'caption'),
            ]))),
            'sticker' => '[figurinha]',
            'location' => '[localização]',
            'contacts' => '[contato]',
            default => '[mensagem não suportada]',
        };
    }

    /**
     * @return array<string, string>
     */
    private function contactNames(array $contacts): array
    {
        return collect($contacts)
            ->filter(fn (array $contact) => filled($contact['wa_id'] ?? null))
            ->mapWithKeys(fn (array $contact) => [
                $contact['wa_id'] => $contact['profile']['name'] ?? null,
            ])
            ->filter()
            ->all();
    }

    private function fallbackUserId(WhatsappAccount $account): ?int
    {
        return $this->fallbackUserId ??= $account->organization
            ?->users()
            ->oldest('id')
            ->value('id');
    }

    private function normalize(string $number): string
    {
        return PhoneNumber::normalize($number);
    }
}
