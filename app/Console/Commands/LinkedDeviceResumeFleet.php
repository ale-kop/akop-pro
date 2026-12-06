<?php

namespace App\Console\Commands;

use App\Support\LinkedDevice\FleetState;
use App\Support\LinkedDevice\Sidecar;
use Illuminate\Console\Command;

/**
 * Clears a fleet stop. The sidecar stops every session at once on a ban
 * signal, and only a person clears it (`Fleet::resumeAll()`): the sessions it
 * stopped come back a few seconds apart, and new connections are taken again.
 *
 * The direct connection is the one way a new number connects, so while the fleet is
 * stopped nobody new gets in — which is why this is a command rather than a
 * call to the control port by hand. Never automatic: whoever runs it has read
 * why the fleet stopped (`direct:status`, the sidecar's log) first. The table
 * of sessions is the sidecar's, outside RLS, so there is no tenant to enter.
 */
class LinkedDeviceResumeFleet extends Command
{
    /** The pre-rename name, kept for one release so a server's supervisor conf keeps running. */
    protected $aliases = ['linked:resume-fleet'];

    protected $signature = 'direct:resume-fleet';

    protected $description = 'Clears a direct-connection fleet stop';

    public function handle(Sidecar $sidecar, FleetState $fleet): int
    {
        $state = $sidecar->resumeFleet();
        $fleet->record($state);

        $this->line('  '.(($state['stopped']['stopped'] ?? false) ? 'Ainda parada.' : 'Liberada.').' As sessões voltam uma de cada vez; acompanhe com direct:status.');

        return self::SUCCESS;
    }
}
