<?php

namespace App\Actions\LinkedDevice;

use App\Exceptions\LinkedDevicePairingRefused;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Support\LinkedDevice\FleetState;
use App\Support\LinkedDevice\Sidecar;
use App\Support\LinkedDevice\SidecarException;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

/**
 * Starts pairing a seller's own WhatsApp by code or QR.
 *
 * The number is always the seller's verified login handset, never one typed
 * in. A code is bound to that number; for QR, the sidecar checks the handset
 * at pair-success before saving or countersigning its identity.
 *
 * Eligibility checks happen before the sidecar is asked. The handset check
 * happens in the client when the phone answers. Runs inside the seller's tenant.
 */
class PairLinkedDevice
{
    public function __construct(
        private readonly Sidecar $sidecar,
        private readonly FleetState $fleet,
    ) {}

    /**
     * How long pairing stays available; the sidecar gives up after three minutes.
     */
    public const CODE_TTL_SECONDS = 180;

    /**
     * @param  string|null  $riskNoticeVersion  the `RiskNotice` the seller agreed to; null from the terminal, where the owner pairs their own phone
     * @return array{0: WhatsappLinkedDevice, 1: string|null} the device and its code or first QR, if still available
     */
    public function handle(User $user, ?string $riskNoticeVersion = null, string $method = 'code'): array
    {
        if (! in_array($method, ['code', 'qr', 'both'], true)) {
            throw new LinkedDevicePairingRefused('Escolha código ou QR Code para conectar.');
        }

        $this->guard($user);

        $history = $this->importsHistory($user);

        try {
            $device = WhatsappLinkedDevice::create([
                'user_id' => $user->id,
                'phone' => PhoneNumber::normalize($user->whatsapp_number),
                'status' => WhatsappLinkedDevice::STATUS_PAIRING,
                'imports_history' => $history,
                'risk_notice_version' => $riskNoticeVersion,
                'risk_acknowledged_at' => $riskNoticeVersion ? now() : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The live-number index spans every organization. The answer says
            // no more than the in-organization one does: that the number is
            // connected somewhere would be a fact about another customer.
            throw new LinkedDevicePairingRefused('Este WhatsApp já está conectado ao AKOP Pro.');
        }
        $device->record('pairing_requested');

        try {
            $code = match ($method) {
                'both' => $this->sidecar->pairBoth($device->id, $device->phone, $history)['code'] ?? null,
                'qr' => $this->sidecar->pairQr($device->id, $device->phone, $history)['qr'],
                default => $this->sidecar->pair($device->id, $device->phone, $history),
            };
        } catch (SidecarException $e) {
            $device->end('system', 'pairing_failed');
            $device->record('pair_refused', ['reason' => $e->getMessage()]);

            throw new LinkedDevicePairingRefused('Não foi possível iniciar a conexão agora. Tente de novo em alguns minutos.', previous: $e);
        }

        // Shown on the card while the seller types it on the phone; never stored
        // with the device, and gone when the sidecar would have given up anyway.
        Cache::put(self::methodKey($device), $method, self::CODE_TTL_SECONDS + 60);
        if ($method === 'code') {
            Cache::put(self::codeKey($device), $code, self::CODE_TTL_SECONDS);
        }

        return [$device, $code];
    }

    /**
     * The organization's history decision, read at pairing and fixed there:
     * "não importar" pairs without history. "Importar" and undecided both go
     * to the seller's triage with history (owner, 2026-11-28) — the triage is
     * a per-chat consent, and an undecided organization does not keep anybody
     * waiting for an administrator.
     */
    private function importsHistory(User $user): bool
    {
        $organization = $user->organization()->first();

        return ! ($organization?->hasDecidedAboutHistoryImport() && ! $organization->import_whatsapp_history);
    }

    public static function codeKey(WhatsappLinkedDevice $device): string
    {
        return "linked-device:pairing-code:{$device->id}";
    }

    public static function methodKey(WhatsappLinkedDevice $device): string
    {
        return "linked-device:pairing-method:{$device->id}";
    }

    private function guard(User $user): void
    {
        // The switch, and a fleet stop the drain last saw: the sidecar would
        // refuse the session anyway, and the seller would read "tente de novo".
        if (! $this->fleet->acceptsPairing()) {
            throw new LinkedDevicePairingRefused('A conexão do WhatsApp está pausada no momento. Tente de novo mais tarde.');
        }

        if (! $user->hasVerifiedWhatsapp()) {
            throw new LinkedDevicePairingRefused('Cadastre o seu WhatsApp primeiro: é esse número que será conectado.');
        }

        if (WhatsappLinkedDevice::live()->where('user_id', $user->id)->exists()) {
            throw new LinkedDevicePairingRefused('Este WhatsApp já está conectado ao AKOP Pro.');
        }

        // Coexistence wins, and the check stays inside the organization: across
        // organizations it would need a SECURITY DEFINER function for a case the
        // product does not have (direct-connection/README.md, decision E).
        $coexistence = WhatsappNumber::query()
            ->get(['display_phone_number'])
            ->contains(fn (WhatsappNumber $number) => PhoneNumber::matches($number->display_phone_number, $user->whatsapp_number));

        if ($coexistence) {
            throw new LinkedDevicePairingRefused('Este número já está conectado ao AKOP Pro pela conexão oficial da Meta.');
        }
    }
}
