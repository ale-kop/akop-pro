<?php

namespace App\Enums;

/**
 * What a `customers` row is. A colleague thread is a conversation between two
 * people on the same team, seen only by its owner (README,
 * "Colleague conversations") — a row that hangs everything a customer has off
 * it and must never be read as one.
 */
enum CustomerKind: string
{
    case Customer = 'customer';
    case Colleague = 'colleague';
}
