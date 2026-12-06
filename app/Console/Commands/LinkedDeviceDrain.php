<?php

namespace App\Console\Commands;

use App\Actions\LinkedDevice\LinkedDeviceCanary;
use App\Actions\LinkedDevice\RecordLinkedDeviceMessages;
use App\Actions\LinkedDevice\SyncLinkedDevice;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\FleetState;
use App\Support\LinkedDevice\Sidecar;
use App\Support\LinkedDevice\SidecarException;
use App\Support\LinkedDevicePulse;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The long-running half of the direct connection on Laravel's side: every few seconds it
 * asks the sidecar for what changed and writes it here. Laravel pulls; the
 * sidecar never calls Laravel (direct-connection/README.md, decision B).
 *
 * A pass is, per live device: its status and trail, then its outbox — every
 * row written here and answered back, and only then forgotten by the sidecar.
 * A drain killed between the two re-reads the same rows next time, and the
 * stanza-id key answers them `duplicate`.
 *
 * It beats `LinkedDevicePulse` on every pass the sidecar answers, so a dead
 * drain and a deaf sidecar raise the same alarm. Run by supervisor as
 * `www-data` (`akop-pro-direct-drain`); it exits on the deploy's
 * `queue:restart` signal like a worker does, so a deploy brings it up on the
 * new code without the program sitting in the workers' group, and after
 * `--max-time` so a long-lived PHP process does not carry its memory forever.
 */
class LinkedDeviceDrain extends Command
{
    /** The pre-rename name, kept for one release so a server's supervisor conf keeps running. */
    protected $aliases = ['linked:drain'];

    protected $signature = 'direct:drain
                            {--once : One pass, then exit}
                            {--max-time=3600 : Seconds before exiting for supervisor to restart}';

    protected $description = 'Keeps direct-connection devices in step with the sidecar';

    private bool $sidecarDown = false;

    /** Pages of the outbox per device per pass, so one busy seller does not starve the rest. */
    private const PAGES_PER_PASS = 20;

    private const PAGE = 100;

    public function __construct(
        private readonly RecordLinkedDeviceMessages $record,
        private readonly LinkedDeviceCanary $canary,
        private readonly FleetState $fleet,
    ) {
        parent::__construct();
    }

    public function handle(Sidecar $sidecar, SyncLinkedDevice $sync, LinkedDevicePulse $pulse): int
    {
        $restartSignal = Cache::get('illuminate:queue:restart');
        $deadline = now()->addSeconds((int) $this->option('max-time'));

        while (true) {
            $this->pass($sidecar, $sync, $pulse);

            if ($this->option('once')
                || Cache::get('illuminate:queue:restart') !== $restartSignal
                || now()->greaterThanOrEqualTo($deadline)) {
                return self::SUCCESS;
            }

            sleep((int) config('akop.direct.drain_every_seconds'));
        }
    }

    private function pass(Sidecar $sidecar, SyncLinkedDevice $sync, LinkedDevicePulse $pulse): void
    {
        try {
            // What the setup flow reads to say "pausada" instead of offering a
            // pairing the sidecar would refuse, and what mails a fleet stop.
            $this->fleet->record($sidecar->fleet());
        } catch (SidecarException $e) {
            // Once per outage, not once per pass: the pulse is the alarm, and
            // a line every ten seconds would bury it.
            if (! $this->sidecarDown) {
                Log::warning('Conexão direta: o sidecar não responde', ['error' => $e->getMessage()]);
            }
            $this->sidecarDown = true;

            return;
        }

        $this->sidecarDown = false;
        $pulse->beat();

        // `whatsapp_linked_devices` is under RLS and this process has no
        // tenant: every organization is entered in turn (AGENTS.md).
        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            Tenancy::runFor($organization->id, function () use ($sidecar, $sync) {
                foreach (WhatsappLinkedDevice::live()->get() as $device) {
                    // One device the sidecar cannot answer for must not stop the rest.
                    rescue(function () use ($sidecar, $sync, $device) {
                        $sync->handle($device);
                        $this->drainOutbox($sidecar, $device);
                        $this->canary->check($device->refresh());
                    });
                }
            });
        }
    }

    private function drainOutbox(Sidecar $sidecar, WhatsappLinkedDevice $device): void
    {
        for ($page = 0; $page < self::PAGES_PER_PASS; $page++) {
            $rows = $sidecar->outbox($device->id, 0, self::PAGE);
            if ($rows === []) {
                return;
            }

            $results = $this->record->handle($device, $rows);
            $sidecar->ack($device->id, $results);

            // What was not written, and why — ids and counts only. Without
            // this a message that never became a row leaves no trace here.
            $skipped = array_count_values(array_filter(array_column($results, 'state'), fn ($state) => $state !== 'created'));
            if ($skipped !== []) {
                Log::info('Conexão direta: linhas não gravadas', ['linked_device_id' => $device->id, 'states' => $skipped]);
            }

            if (count($rows) < self::PAGE) {
                return;
            }
        }
    }
}
