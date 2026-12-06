<?php

namespace App\Console\Commands;

use App\Actions\LinkedDevice\UnlinkLinkedDevice;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/**
 * Removes a seller's direct-connection device from their phone and ends it.
 */
class LinkedDeviceUnlink extends Command
{
    /** The pre-rename name, kept for one release so a server's supervisor conf keeps running. */
    protected $aliases = ['linked:unlink'];

    protected $signature = 'direct:unlink {user : The id of the seller whose device is removed}';

    protected $description = 'Removes a seller’s direct-connection device from their phone';

    public function handle(UnlinkLinkedDevice $unlink): int
    {
        $user = User::withoutGlobalScope('organization')->find($this->argument('user'));
        if (! $user) {
            $this->error('Usuário não encontrado.');

            return self::FAILURE;
        }

        return Tenancy::runFor($user->organization_id, function () use ($unlink, $user) {
            $device = WhatsappLinkedDevice::live()->where('user_id', $user->id)->first();
            if (! $device) {
                $this->error('Nenhum aparelho da conexão direta conectado para este usuário.');

                return self::FAILURE;
            }

            $outcome = $unlink->handle($device);
            $this->line(match ($outcome) {
                'result', 'stream_401' => "  Removido do celular ({$outcome}).",
                default => "  Sem confirmação ({$outcome}): remova \"Google Chrome (macOS)\" em Aparelhos conectados.",
            });

            return self::SUCCESS;
        });
    }
}
