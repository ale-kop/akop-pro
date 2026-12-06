<?php

namespace App\Enums;

enum UsageKind: string
{
    case AiCall = 'ai_call';
    case WhatsappOutbound = 'whatsapp_outbound';

    public function label(): string
    {
        return match ($this) {
            self::AiCall => 'Chamada de IA',
            self::WhatsappOutbound => 'Mensagem enviada',
        };
    }
}
