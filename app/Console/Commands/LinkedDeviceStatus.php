<?php

namespace App\Console\Commands;

use App\Actions\LinkedDevice\SyncLinkedDevice;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\Sidecar;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Brings every live direct-connection device up to date with the sidecar and prints
 * the fleet: ids, states and counts, never a number or a name.
 *
 * Walks the organizations through `akop_organizations()` and enters each one,
 * because `whatsapp_linked_devices` is under RLS and a command has no tenant
 * (AGENTS.md, "A one-shot that has to touch every tenant").
 */
class LinkedDeviceStatus extends Command
{
    /** The pre-rename name, kept for one release so a server's supervisor conf keeps running. */
    protected $aliases = ['linked:status'];

    protected $signature = 'direct:status';

    protected $description = 'Syncs live direct-connection devices with the sidecar and prints the fleet';

    public function handle(Sidecar $sidecar, SyncLinkedDevice $sync): int
    {
        $fleet = $sidecar->fleet();
        $this->line('  Frota: '.(($fleet['stopped']['stopped'] ?? false) ? 'PARADA ('.($fleet['stopped']['reason'] ?? '?').')' : 'ativa'));

        $rows = [];
        $counts = [];
        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            Tenancy::runFor($organization->id, function () use ($sidecar, $sync, &$rows, &$counts) {
                foreach (WhatsappLinkedDevice::live()->get() as $device) {
                    $sync->handle($device);
                    $device->refresh();
                    $rows[] = [$device->id, $device->organization_id, $device->user_id, $device->status, $device->platform, $device->triage_state, $device->last_connected_at?->format('d/m H:i')];
                    $counts[$device->id] = rescue(fn () => $sidecar->device($device->id)['counts'] ?? null, null, false);
                }
            });
        }

        $this->table(['#', 'org', 'user', 'status', 'platform', 'triagem', 'conectado em'], $rows);

        // Since the sidecar last started: `scope:kind:where it went`, and the
        // decryption failures. Counts only, never content.
        foreach ($counts as $id => $deviceCounts) {
            foreach (['messages' => 'mensagens', 'failures' => 'falhas'] as $bucket => $label) {
                $line = collect($deviceCounts[$bucket] ?? [])->map(fn ($n, $key) => "{$key}={$n}")->implode('  ');
                $this->line("  #{$id} {$label}: ".($line ?: '—'));
            }
        }

        return self::SUCCESS;
    }
}
