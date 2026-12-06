<?php

namespace App\Actions\LinkedDevice;

use App\Actions\WhatsApp\ResolveWhatsAppCustomer;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\WhatsappLinkedDevice;
use App\Support\WhatsApp\MessageFingerprint;

/**
 * "Apagar para todos" and an edit, as the direct connection received them: a protocol
 * message naming another by its stanza id.
 *
 * The sender's command stands (decided by the owner on 2026-10-27) — but only
 * the original's sender may give it. The protocol carries no proof that the
 * revoker wrote what they revoke, so the row is found by the key it was
 * written under, which already holds the customer and the direction: a
 * customer's delete finds only the customer's own message, and the seller's
 * only the seller's. Otherwise a contact on a modified client could erase the
 * seller's promise from the CRM (direct-connection/README.md, "Deleted for everyone").
 *
 * Nothing here creates a customer: a change to a conversation nobody wrote
 * down has nothing to change.
 */
class ApplyLinkedDeviceChange
{
    public const REVOKED_TEXT = '[mensagem apagada]';

    public function __construct(private readonly ResolveWhatsAppCustomer $resolveCustomer) {}

    /**
     * @return array{0: string, 1: Customer|null}
     */
    public function handle(WhatsappLinkedDevice $device, array $row): array
    {
        $customer = $this->resolveCustomer->find((string) $row['number'], $device->user_id);
        if (! $customer) {
            return ['skipped:target_missing', null];
        }

        $direction = ($row['fromMe'] ?? false) ? 'out' : 'in';
        $target = $this->row($device, $customer, $direction, (string) $row['target']);

        if (! $target) {
            $theirs = $this->row($device, $customer, $direction === 'out' ? 'in' : 'out', (string) $row['target']);

            return [$theirs ? "skipped:{$row['kind']}_not_sender" : 'skipped:target_missing', null];
        }

        if (filled($target->metadata['revoked_at'] ?? null)) {
            return ['duplicate', null];
        }

        return $row['kind'] === 'revoke'
            ? $this->revoke($target, $customer)
            : $this->edit($target, $customer, (string) $row['text']);
    }

    /**
     * The row stays — its time and direction say something was said — and
     * what was said goes: the words, the file (one model at a time, so
     * MediaLibrary deletes it), a voice note's transcript with its content.
     * The `dedup_key` stays: built from the stanza id, it gives nothing back,
     * and a redelivered original lands on it as a duplicate.
     *
     * @return array{0: string, 1: Customer}
     */
    private function revoke(Interaction $target, Customer $customer): array
    {
        $target->getMedia(Interaction::ATTACHMENTS)->each->delete();

        $metadata = $target->metadata ?? [];
        unset($metadata['media']['filename']);
        foreach (['attachment', 'transcription'] as $job) {
            if (isset($metadata[$job])) {
                $metadata[$job] = ['status' => 'revoked'];
            }
        }

        $target->update([
            'content' => self::REVOKED_TEXT,
            'metadata' => [...$metadata, 'revoked_at' => now()->toIso8601String()],
        ]);

        return ['revoked', $customer];
    }

    /** The new words in place; the key and the moment stay the original's. @return array{0: string, 1: Customer} */
    private function edit(Interaction $target, Customer $customer, string $text): array
    {
        $target->update([
            'content' => $text,
            'metadata' => [...$target->metadata ?? [], 'edited_at' => now()->toIso8601String()],
        ]);

        return ['edited', $customer];
    }

    private function row(WhatsappLinkedDevice $device, Customer $customer, string $direction, string $stanzaId): ?Interaction
    {
        return Interaction::where('dedup_key', MessageFingerprint::stanza($customer->id, $direction, $stanzaId))
            ->where('user_id', $device->user_id)
            ->first();
    }
}
