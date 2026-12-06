<?php

namespace App\Enums;

enum InteractionType: string
{
    case Call = 'call';
    case Email = 'email';
    case WhatsApp = 'whatsapp';
    case Meeting = 'meeting';
    case Note = 'note';
    case LinkedIn = 'linkedin';
    case Other = 'other';

    /**
     * The kinds a person may log by hand.
     *
     * `WhatsApp` is deliberately absent, and it is the only one. A row of that
     * type is a message that actually went through Meta — the timeline draws a
     * delivery receipt on it, `MessageLog` counts it, and the silence alert
     * reads it as traffic. Typed in by hand it would be a message that looks
     * delivered and never left, which is the one thing this table must never
     * contain.
     *
     * @return array<int, self>
     */
    public static function loggable(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $type) => $type !== self::WhatsApp,
        ));
    }

    /**
     * The ways a salesperson can reach out, and the only channels a
     * recommendation may name.
     *
     * The inverse of `loggable()`, near enough, and deliberately the same
     * vocabulary rather than one of its own: a suggested channel is the type of
     * the `Interaction` that will exist once the seller acts on it. `Note`,
     * `LinkedIn` and `Other` are absent — a note is not a way to reach anybody,
     * and LinkedIn is a channel this app records, never one it advises writing
     * through.
     *
     * @return array<int, self>
     */
    public static function channels(): array
    {
        return [self::WhatsApp, self::Call, self::Email, self::Meeting];
    }

    public function label(): string
    {
        return match ($this) {
            self::Call => 'Ligação',
            self::Email => 'E-mail',
            self::WhatsApp => 'WhatsApp',
            self::Meeting => 'Reunião',
            self::Note => 'Nota',
            self::LinkedIn => 'LinkedIn',
            self::Other => 'Outro',
        };
    }

    /**
     * Heroicon (outline) used in the timeline.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Call => 'phone',
            self::Email => 'envelope',
            self::WhatsApp => 'chat-bubble-left-right',
            self::Meeting => 'users',
            self::Note => 'pencil-square',
            self::LinkedIn => 'briefcase',
            self::Other => 'ellipsis-horizontal',
        };
    }
}
