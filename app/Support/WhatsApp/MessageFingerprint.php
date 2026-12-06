<?php

namespace App\Support\WhatsApp;

use Carbon\CarbonInterface;

/**
 * The identity of a text message, from the message itself.
 *
 * A number being moved over means Coexistence can briefly see one conversation
 * as two, sharing no id, so what identifies a message has to come from the
 * message: who it was between, which way it went, the second it was sent (from
 * WhatsApp's own server timestamp) and what it said.
 *
 * **Only plain text is keyed, on purpose.** A customer's album is three photos
 * in one second behind one `[imagem]` marker; a content key would call them one
 * message and silently drop two.
 */
class MessageFingerprint
{
    /**
     * Null for anything that cannot be told apart by what it says.
     */
    public static function content(
        int $customerId,
        string $direction,
        CarbonInterface $at,
        string $type,
        ?string $body,
    ): ?string {
        $body = static::normalize($body);

        if ($type !== 'text' || $body === '') {
            return null;
        }

        return static::hash($customerId, $direction, $at->getTimestamp(), $body);
    }

    /**
     * The key of a message the direct connection received: its stanza id, for every kind,
     * text included (direct-connection/README.md, "One key"). A message reaches the sidecar more
     * than once in ordinary operation — a re-delivery, a history chunk, a
     * retry that finally decrypts — and every copy carries the same id. The
     * body is never part of it, so nothing on a row deleted for everyone can
     * be guessed back into its words. The prefix is the positive criterion:
     * a key either has this shape or it does not.
     */
    public static function stanza(int $customerId, string $direction, string $stanzaId): string
    {
        return 'ld:'.sha1("{$customerId}|{$direction}|{$stanzaId}");
    }

    /**
     * Trimmed, composed and with one kind of line break — the differences a
     * channel can introduce into the same text without anyone editing it.
     */
    private static function normalize(?string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", (string) $body);

        return trim($body);
    }

    private static function hash(int $customerId, string $direction, int $second, string $body): string
    {
        return sha1("{$customerId}|{$direction}|{$second}|{$body}");
    }
}
