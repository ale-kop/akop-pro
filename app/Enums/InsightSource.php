<?php

namespace App\Enums;

enum InsightSource: string
{
    case AI = 'ai';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::AI => 'IA',
            self::Manual => 'Manual',
        };
    }
}
