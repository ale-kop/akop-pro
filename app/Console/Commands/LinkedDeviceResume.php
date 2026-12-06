<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\Sidecar;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/**
 * Reconnects a seller's direct-connection session the sidecar stopped — the breaker,
 * a replaced connection, a reconnect storm. Never automatic: whoever runs it
 * has read the trail (`direct:status`, the device's events) first.
 */
class LinkedDeviceResume extends Command
{
    /** The pre-rename name, kept for one release so a server's supervisor conf keeps running. */
    protected $aliases = ['linked:resume'];

    protected $signature = 'direct:resume {user : The id of the seller whose device reconnects}';

    protected $description = 'Reconnects a seller’s stopped direct-connection session';

    public function handle(Sidecar $sidecar): int
    {
        $user = User::withoutGlobalScope('organization')->find($this->argument('user'));
        if (! $user) {
            $this->error('Usuário não encontrado.');

            return self::FAILURE;
        }

        return Tenancy::runFor($user->organization_id, function () use ($sidecar, $user) {
            $device = WhatsappLinkedDevice::live()->where('user_id', $user->id)->first();
            if (! $device) {
                $this->error('Nenhum aparelho da conexão direta conectado para este usuário.');

                return self::FAILURE;
            }

            $state = $sidecar->resume($device->id);
            $this->line('  '.($state['status'] ?? '?').' — acompanhe com direct:status.');

            return self::SUCCESS;
        });
    }
}
