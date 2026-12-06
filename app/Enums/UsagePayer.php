<?php

namespace App\Enums;

/**
 * Whose money it is.
 *
 * The support console shows both figures side by side and never adds them: one
 * is what AKOP Pro owes for serving this organization, the other is what the
 * organization owes Meta for its own traffic. A single total mixing them would
 * be nobody's invoice.
 */
enum UsagePayer: string
{
    case Akop = 'akop';
    case Organization = 'organization';

    public function label(): string
    {
        return match ($this) {
            self::Akop => 'Custo AKOP Pro',
            self::Organization => 'Consumo da organização',
        };
    }
}
