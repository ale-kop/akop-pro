<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\User;

/**
 * "Parar" — one word, and the notices stop.
 *
 * Turning them off must never cost the pairing. Opting back in would otherwise
 * mean sending a code from the phone again, and a mute that expensive is one
 * people replace with blocking the number — which Meta counts against the
 * quality rating of every message the platform sends, for every customer.
 */
class StopCommand implements AssistantCommand
{
    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $seller->update(['whatsapp_notices' => false]);

        return 'Pronto, não te mando mais avisos automáticos. '
            .'Você continua podendo perguntar sobre seus clientes por aqui — e é só mandar *avisos* para religar.';
    }
}
