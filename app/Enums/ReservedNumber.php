<?php

namespace App\Enums;

/**
 * Why a phone number can never belong to a customer.
 *
 * The distinction is not bookkeeping: the three cases read completely
 * differently to whoever typed the number into the field, and "número
 * reservado" explains none of them.
 */
enum ReservedNumber: string
{
    case Assistant = 'assistant';
    case SellerHandset = 'seller_handset';
    case OrganizationNumber = 'organization_number';

    public function message(): string
    {
        return match ($this) {
            self::Assistant => 'Este é o número do assistente do AKOP Pro, não o de um cliente.',
            self::SellerHandset => 'Este número é o de um vendedor da equipe, não o de um cliente.',
            self::OrganizationNumber => 'Este é um número de WhatsApp da organização, não o de um cliente.',
        };
    }
}
