<?php

namespace App\Enums;

enum CustomerSource: string
{
    case Manual = 'manual';
    case WhatsApp = 'whatsapp';
    case LinkedIn = 'linkedin';
    case WhatsAppWeb = 'whatsapp_web';
    case Import = 'import';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::WhatsApp => 'WhatsApp',
            self::LinkedIn => 'LinkedIn',
            self::WhatsAppWeb => 'WhatsApp Web',
            self::Import => 'Importação',
            self::Other => 'Outro',
        };
    }
}
