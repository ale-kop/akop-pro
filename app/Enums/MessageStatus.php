<?php

namespace App\Enums;

/**
 * Delivery state of an outgoing message, coming from the webhook's `statuses`
 * array.
 *
 * `rank()` lives here because webhook delivery order is not guaranteed: the
 * writer (RecordWhatsAppEvent) and the reader (the timeline) have to agree on
 * what counts as "further along", and two separate tables would drift apart.
 */
enum MessageStatus: string
{
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';

    public static function tryFromValue(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }

    /**
     * `failed` is terminal: nothing arriving later overwrites it.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Sent => 1,
            self::Delivered => 2,
            self::Read => 3,
            self::Failed => 99,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'Enviada',
            self::Delivered => 'Entregue',
            self::Read => 'Lida',
            self::Failed => 'Falhou',
        };
    }

    /**
     * Heroicon (outline) representing the state in the timeline.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Sent => 'check',
            self::Delivered, self::Read => 'check-circle',
            self::Failed => 'exclamation-triangle',
        };
    }

    /**
     * Only 'read' and 'failed' deserve color: the rest is visual noise in a list
     * where almost everything arrives.
     */
    public function toneClasses(): string
    {
        return match ($this) {
            self::Read => 'text-good',
            self::Failed => 'text-bad',
            default => 'text-faint',
        };
    }
}
