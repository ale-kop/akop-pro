<?php

namespace App\Console\Commands;

use App\Actions\LinkedDevice\PairLinkedDevice;
use App\Actions\LinkedDevice\SyncLinkedDevice;
use App\Exceptions\LinkedDevicePairingRefused;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/**
 * Pairs a seller's WhatsApp to the direct connection from the terminal — phase 1, step 1a,
 * before the pairing card exists. Prints the code, then waits for the phone.
 */
class LinkedDevicePair extends Command
{
    /** The pre-rename name, kept for one release so a server's supervisor conf keeps running. */
    protected $aliases = ['linked:pair'];

    protected $signature = 'direct:pair {user : The id of the seller whose login handset is paired}';

    protected $description = 'Pairs a seller’s WhatsApp to the direct connection and waits for the phone';

    private const WAIT_SECONDS = 180;

    public function handle(PairLinkedDevice $pair, SyncLinkedDevice $sync): int
    {
        // `users` is outside RLS; the named scope is dropped, never the soft-delete one.
        $user = User::withoutGlobalScope('organization')->find($this->argument('user'));
        if (! $user) {
            $this->error('Usuário não encontrado.');

            return self::FAILURE;
        }

        return Tenancy::runFor($user->organization_id, function () use ($pair, $sync, $user) {
            try {
                [$device, $code] = $pair->handle($user);
            } catch (LinkedDevicePairingRefused $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->newLine();
            $this->line("  No celular: Aparelhos conectados → Conectar com número de telefone → <info>{$code}</info>");
            $this->line('  Aparece como "Google Chrome (macOS)".');
            $this->newLine();

            $deadline = now()->addSeconds(self::WAIT_SECONDS);
            while (now()->lessThan($deadline)) {
                sleep(3);
                $sync->handle($device);
                $device->refresh();

                if ($device->status === 'connected' || $device->isEnded()) {
                    break;
                }
            }

            $this->line("  Aparelho #{$device->id}: {$device->status}".($device->platform ? " ({$device->platform}".($device->business ? ', Business' : '').')' : ''));

            return $device->status === 'connected' ? self::SUCCESS : self::FAILURE;
        });
    }
}
