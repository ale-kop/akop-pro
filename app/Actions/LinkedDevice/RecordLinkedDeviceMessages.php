<?php

namespace App\Actions\LinkedDevice;

use App\Actions\WhatsApp\ResolveWhatsAppCustomer;
use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Jobs\StoreWhatsAppAttachment;
use App\Jobs\TranscribeWhatsAppAudio;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\WhatsappLinkedDevice;
use App\Support\WhatsApp\MessageFingerprint;
use App\Support\WhatsApp\PhoneNumber;
use App\Support\WhatsApp\ReservedNumbers;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Writes what the direct connection received into the CRM: the third writer of
 * `InteractionType::WhatsApp`, beside the webhook and our own sender (direct-connection/README.md,
 * decision 6; AGENTS.md, "Two rules for anything that writes an Interaction").
 * These rows are messages a customer or a seller actually sent, which is what
 * the type means — they did not go through Meta, so they carry
 * `metadata.source = linked_device` and stay out of `MessageLog`.
 *
 * Every row gets an answer, and the answer is what lets the sidecar forget it:
 * `created`, `duplicate`, or `skipped:<reason>`. A row carrying a file also
 * answers `media: true` when it was written, so the sidecar keeps the file's
 * keys for the job that fetches it (direct-connection/README.md, "Media"); the job releases them. Laravel decides, whatever the
 * sidecar believed — a row is refused by **the moment it was received**, never
 * by what the device is now, so a brake or a pause never turns consented,
 * received messages into deleted ones.
 *
 * Runs inside the device's tenant (`direct:drain` enters it).
 */
class RecordLinkedDeviceMessages
{
    /** What changes a row the customer reads differently — and so re-reads the conversation. */
    private const TOUCHES = ['created', 'updated', 'revoked', 'edited'];

    /** The last millisecond of the year 9999. */
    private const LATEST_MS = 253_402_300_799_999;

    public function __construct(
        private readonly ResolveWhatsAppCustomer $resolveCustomer,
        private readonly ApplyLinkedDeviceChange $applyChange,
        private readonly LinkedDeviceCanary $canary,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows  as the sidecar's outbox serves them
     * @return list<array{seq: int, state: string, media?: bool}>
     */
    public function handle(WhatsappLinkedDevice $device, array $rows): array
    {
        $touched = [];
        $results = [];

        foreach ($rows as $row) {
            $row = $this->withoutNulBytes($row);
            [$state, $customer] = $this->answer($device, $row);
            $results[] = ['seq' => (int) $row['seq'], 'state' => $state]
                // A duplicate too: the drain may have died between writing the
                // row and acknowledging it, with the job still to run.
                + (in_array($state, ['created', 'duplicate', 'updated'], true) && $this->fetches($row) ? ['media' => true] : []);
            if (in_array($state, self::TOUCHES, true) && $customer) {
                $touched[$customer->id] = $customer;
            }
        }

        // The same re-read the webhook queues for every customer a message
        // touched: it is what keeps the insight, the deal and the tasks current.
        foreach ($touched as $customer) {
            AnalyzeConversationHistory::queueFor($customer);
        }

        return $results;
    }

    /**
     * One row's answer, whatever the row holds. The sender writes most of it,
     * and an exception here leaves the whole batch unacknowledged: the sidecar
     * serves it again on every pass, and nothing behind it is ever written.
     *
     * Only what the row itself causes is answered. A database that is down or
     * a deadlock says nothing about the row, so it still throws, and the batch
     * is read again.
     *
     * @return array{0: string, 1: Customer|null}
     */
    private function answer(WhatsappLinkedDevice $device, array $row): array
    {
        if ($this->isMalformed($row)) {
            return ['skipped:malformed', null];
        }

        try {
            return $this->record($device, $row);
        } catch (QueryException $e) {
            // SQLSTATE class 22, "data exception": PostgreSQL refused a value.
            if (! str_starts_with((string) $e->getCode(), '22')) {
                throw $e;
            }

            // Never the exception itself: its message carries the bindings,
            // which are the words of somebody's conversation.
            report(new RuntimeException("direct-connection row refused by the database on device {$device->id} (SQLSTATE {$e->getCode()})"));

            return ['skipped:unwritable', null];
        }
    }

    /**
     * PostgreSQL stores no NUL: a text column cuts the value there, and the
     * expression indexes over `metadata` refuse the whole row. No message
     * needs one, so it goes and the message stays.
     */
    private function withoutNulBytes(array $row): array
    {
        array_walk_recursive($row, function (&$value) {
            $value = is_string($value) ? str_replace("\0", '', $value) : $value;
        });

        return $row;
    }

    /** A number no phone has, or a moment no timestamp holds. */
    private function isMalformed(array $row): bool
    {
        $at = $row['at'] ?? 0;

        return (filled($row['number'] ?? null) && ! preg_match('/^\d{1,20}$/D', (string) $row['number']))
            || ! is_numeric($at) || $at < 0 || $at > self::LATEST_MS;
    }

    /**
     * @return array{0: string, 1: Customer|null}
     */
    private function record(WhatsappLinkedDevice $device, array $row): array
    {
        $receivedAt = Carbon::createFromTimestampMs((int) $row['receivedAt'], config('app.timezone'));

        if ($device->user_id === null || ($device->ended_at && $receivedAt->greaterThan($device->ended_at))) {
            return ['skipped:device_not_live', null];
        }

        // Stamped by the socket that read the message. A row claiming another
        // number is a bug inside a process that holds every seller's session —
        // reported with ids only, and written nowhere, least of all into a
        // tenant that would then hold evidence of another tenant's messages.
        if (! PhoneNumber::matches((string) ($row['receivedBy'] ?? ''), $device->phone)) {
            report(new RuntimeException("direct-connection row from another number on device {$device->id}"));

            return ['skipped:not_this_device', null];
        }

        if (blank($row['number'] ?? null)) {
            return ['skipped:unresolved_lid', null];
        }

        // AKOP Pro's own assistant writing to the seller: never a customer, and
        // the canary's answer (see LinkedDeviceCanary) — when it arrived live.
        // History replays the old notices at pairing, and those prove nothing
        // about whether today's reached the device.
        if (! ($row['fromMe'] ?? false) && PhoneNumber::matches((string) $row['number'], (string) config('services.whatsapp.assistant.number'))) {
            if (($row['via'] ?? null) === 'live') {
                $this->canary->seen($device);
            }

            return ['canary', null];
        }

        // Any other business's template is nobody's conversation. The sidecar
        // passes templates on, with no words, only so the assistant's notice —
        // a template, most mornings — can answer the canary above.
        if (($row['kind'] ?? null) === 'template') {
            return ['skipped:template', null];
        }

        if (in_array($row['kind'] ?? null, ['revoke', 'edit'], true)) {
            return $this->applyChange->handle($device, $row);
        }

        // The name the contact chose for themselves, as the webhook's profile
        // name is; it also replaces a number standing in for one.
        $name = Str::limit(trim((string) ($row['pushName'] ?? '')), 120, '') ?: null;
        $customer = $this->resolveCustomer->handle((string) $row['number'], $name, $device->user_id, fn () => $device->user_id);
        if (! $customer) {
            // Which of the three, so the drain's log says whether a test
            // message came from a colleague's handset or our own number.
            return ['skipped:reserved:'.ReservedNumbers::matching((string) $row['number'])?->value, null];
        }

        $direction = ($row['fromMe'] ?? false) ? 'out' : 'in';
        $key = MessageFingerprint::stanza($customer->id, $direction, (string) $row['id']);

        try {
            // A savepoint: in PostgreSQL a violation aborts the surrounding
            // transaction otherwise.
            $interaction = DB::transaction(fn () => Interaction::create([
                'customer_id' => $customer->id,
                'user_id' => $device->user_id,
                'type' => InteractionType::WhatsApp,
                'content' => (string) $row['text'],
                // In the app's timezone, for the reason every Carbon built from
                // a timestamp needs it (AGENTS.md, "Dates & timezone").
                'occurred_at' => Carbon::createFromTimestampMs((int) $row['at'], config('app.timezone')),
                'dedup_key' => $key,
                'metadata' => [
                    'source' => Interaction::SOURCE_LINKED_DEVICE,
                    'direction' => $direction,
                    // Never `wa_id`: Meta uses that for a phone number.
                    'wa_stanza_id' => (string) $row['id'],
                    'type' => $row['kind'] ?? null,
                    'via' => $row['via'] ?? null,
                    'linked_device_id' => $device->id,
                    ...$this->mediaMetadata($row),
                    // Its sender deleted it before it got here (see capture.js).
                    ...(($row['revoked'] ?? false) ? ['revoked_at' => now()->toIso8601String()] : []),
                ],
            ]));
        } catch (UniqueConstraintViolationException) {
            return [$this->fillInMarker($key, $row) ? 'updated' : 'duplicate', $customer];
        }

        $this->queueMediaFetch($interaction, $row);

        return ['created', $customer];
    }

    /**
     * A message first written as "não pôde ser lida" that decrypted after all:
     * the same key, so the marker row becomes the message, in place — one row,
     * never a second to merge (direct-connection/README.md, "Decryption failures").
     */
    private function fillInMarker(string $key, array $row): bool
    {
        if (($row['kind'] ?? null) === 'undecryptable') {
            return false;
        }

        $marker = Interaction::where('dedup_key', $key)->first();
        if (! $marker || ($marker->metadata['type'] ?? null) !== 'undecryptable') {
            return false;
        }

        $marker->update([
            'content' => (string) $row['text'],
            'metadata' => [
                ...$marker->metadata,
                'type' => $row['kind'] ?? null,
                'late_decrypt_at' => now()->toIso8601String(),
                ...$this->mediaMetadata($row),
            ],
        ]);
        $this->queueMediaFetch($marker, $row);

        return true;
    }

    /**
     * The sidecar sends `media` only for a file it holds keys for: a live
     * image, voice note or document, under the webhook's 16 MB cap, outside a
     * disappearing chat. History never carries one — the webhook does not
     * fetch an import's files either, and those are mostly expired.
     */
    private function fetches(array $row): bool
    {
        return is_array($row['media'] ?? null) && in_array($row['kind'] ?? null, ['image', 'audio', 'document'], true);
    }

    /**
     * The webhook's shape (`RecordWhatsAppEvent::mediaMetadata()`), so the
     * timeline and both jobs read these rows without knowing the channel —
     * with `ref`, the row's place in the sidecar, where the webhook has
     * Meta's media id.
     *
     * @return array<string, mixed>
     */
    private function mediaMetadata(array $row): array
    {
        if (! $this->fetches($row)) {
            return [];
        }

        $media = ['ref' => (int) $row['seq'], 'mime' => $row['media']['mime'] ?? null];

        if ($row['kind'] === 'audio') {
            return [
                'media' => [...$media, 'voice' => (bool) ($row['media']['voice'] ?? false)],
                'transcription' => ['status' => 'pending'],
            ];
        }

        return [
            // The sender's phone chose this name: text, never a path (see
            // StoreWhatsAppAttachment).
            'media' => [...$media, 'filename' => $row['media']['fileName'] ?? null],
            'attachment' => ['status' => 'pending'],
        ];
    }

    private function queueMediaFetch(Interaction $interaction, array $row): void
    {
        if (! $this->fetches($row)) {
            return;
        }

        match ($row['kind']) {
            'audio' => TranscribeWhatsAppAudio::dispatch($interaction->organization_id, $interaction->id),
            default => StoreWhatsAppAttachment::dispatch($interaction->organization_id, $interaction->id),
        };
    }
}
