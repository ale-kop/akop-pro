<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\User;

/**
 * The counterpart to `StopCommand`, and the reason stopping is cheap: notices
 * come back without pairing the handset again.
 */
class ResumeCommand implements AssistantCommand
{
    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $seller->update(['whatsapp_notices' => true]);

        return $seller->receivesDeliveryNotices()
            ? 'Avisos religados. Te aviso quando um cliente esfriar ou uma mensagem sua não for entregue.'
            : 'Avisos religados. Te aviso quando um cliente esfriar.';
    }
}
