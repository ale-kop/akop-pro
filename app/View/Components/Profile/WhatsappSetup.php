<?php

namespace App\View\Components\Profile;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\LinkedDevice\PairLinkedDevice;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Services\DashboardOverviewService;
use App\Support\LinkedDevice\FleetState;
use App\Support\LinkedDevice\Sidecar;
use App\Support\LinkedDevice\SidecarException;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;
use App\View\Components\Concerns\Renderable;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\Component;

/**
 * "Configure seu WhatsApp" — the steps that put a person's WhatsApp into
 * AKOP Pro, drawn as one screen at a time inside `#focus-modal`.
 *
 * Two steps, in the order they have to happen:
 *
 * 1. **Telefone** — the pairing (`PAREAR`). It comes first because the number
 *    connected next has to be this same handset (`PairLinkedDevice` binds it).
 * 2. **Conexão** — the direct connection: the risk notice, the consent, the pairing by code
 *    or QR Code. The same way for a WhatsApp Business app and a personal
 *    WhatsApp (owner, 2026-11-28): Meta's Embedded Signup asked for a Facebook
 *    login, and that is where people gave up.
 *
 * Meta's popup is left for one thing: a line already connected through
 * Coexistence whose token expired or that went quiet (`reconnect`). That
 * screen keeps the organization's history decision before it, because Meta's
 * import window governs it and never reopens.
 *
 * Each screen is a function of the facts on record (`screen()`), never of
 * something chosen in the browser: every write on the way answers with this
 * slot, and a screen that depended on client state would reset under it.
 *
 * The home shows only where this stands (`WhatsappSetupEntry`); the flow opens
 * from there, away from the rest of the app, the way a checkout does.
 *
 * **Who reaches Meta**, on `reconnect`: an administrator, or the holder of
 * the line renewing it (`WhatsappAccountPolicy::renew`), both through the
 * session-backed `whatsapp.signup.*`.
 *
 * It is a slot, and it polls while a pairing code is outstanding: what
 * completes the pairing is a message on Meta's webhook, or the sidecar's
 * pair-success read by `direct:drain`, not anything in this tab.
 */
class WhatsappSetup extends Component
{
    use Renderable;

    public const SLOT_ID = 'whatsapp-setup-slot';

    public function __construct(public User $user) {}

    public static function slot(User $user): array
    {
        return (new static($user))->toSlot();
    }

    public function render()
    {
        return view('profile.partials.whatsapp-setup', $this->facts(withPairing: true));
    }

    /**
     * Everything both renderings read. The entry on the home passes
     * `withPairing: false`: it never draws the direct connection's QR Code, and asking the
     * sidecar for one on every poll would be a call made twice for nothing.
     *
     * @return array<string, mixed>
     */
    protected function facts(bool $withPairing): array
    {
        $assistantNumber = PhoneNumber::normalize(config('services.whatsapp.assistant.number'));

        // Nothing here can be finished without AKOP Pro's own number — that is
        // our configuration missing, not something the person can act on. The
        // empty slot still renders, so a response carrying it lands somewhere.
        if (blank($assistantNumber)) {
            return ['slotId' => static::SLOT_ID, 'available' => false];
        }

        $organization = Tenancy::current()?->loadMissing('historyImportDecidedBy');

        $phoneDone = $this->user->hasVerifiedWhatsapp();
        $awaitingCode = ! $phoneDone
            && filled($this->user->whatsapp_pairing_code)
            && $this->user->whatsapp_pairing_expires_at?->isFuture();
        $pairingMessage = $awaitingCode ? PairSellerNumber::KEYWORD.' '.$this->user->whatsapp_pairing_code : null;
        $pairingUrl = $awaitingCode ? 'https://wa.me/'.$assistantNumber.'?text='.rawurlencode($pairingMessage) : null;

        // Read the way the dashboard reads it: `connected`, `token_expired`,
        // `silent`, or null when there is no line at all.
        $health = app(DashboardOverviewService::class)->whatsappHealth($this->user);
        $lineState = $health['number'] ? ($health['issue'] ?? 'connected') : null;

        // The direct connection is how a number connects. Offered only where Coexistence has
        // no line for this person, and only while the channel takes pairings
        // (`PairLinkedDevice`'s guard, stated again here so the flow never
        // offers what the server refuses).
        $linked = WhatsappLinkedDevice::live()->where('user_id', $this->user->id)->latest('id')->first();
        $linkedConnected = in_array($linked?->status, ['connected', 'reconnecting'], true);
        $linkedPairing = $linked?->status === WhatsappLinkedDevice::STATUS_PAIRING;
        $linkedMethod = $linkedPairing ? Cache::get(PairLinkedDevice::methodKey($linked), 'code') : null;
        $linkedPairingData = $withPairing && in_array($linkedMethod, ['qr', 'both'], true) ? $this->pairingData($linked) : [];
        $channelOpen = app(FleetState::class)->acceptsPairing();
        $linkedOffered = $phoneDone && $lineState === null && $linked === null && $channelOpen;

        $lineDone = $lineState === 'connected' || $linkedConnected;

        $decided = (bool) $organization?->hasDecidedAboutHistoryImport();
        $canDecide = $organization !== null && $this->user->can('update', $organization);
        $configId = config('services.whatsapp.signup_config_id');

        $screen = match (true) {
            ! $phoneDone => 'phone',
            $linkedPairing => 'linked-pairing',
            $linked !== null && ! $linkedConnected => $linked->isHeldByFleetStop() ? 'linked-held' : 'linked-stopped',
            $lineDone => 'done',
            in_array($lineState, ['token_expired', 'silent'], true) => 'reconnect',
            ! $channelOpen => 'unavailable',
            default => 'connect',
        };

        return [
            'slotId' => static::SLOT_ID,
            'available' => true,
            'user' => $this->user,
            'organization' => $organization,
            'screen' => $screen,
            'steps' => $this->steps($screen, $phoneDone, $decided, $canDecide, $lineDone),
            'phoneDone' => $phoneDone,
            'awaitingCode' => $awaitingCode,
            'lineState' => $lineState,
            'lineDone' => $lineDone,
            'needsFixing' => in_array($lineState, ['token_expired', 'silent'], true) || $screen === 'linked-stopped',
            'businessNumber' => $health['number'],
            'handset' => PhoneNumber::display($this->user->whatsapp_number),
            'doneCount' => (int) $phoneDone + (int) $lineDone,
            'decided' => $decided,
            'canDecide' => $canDecide,
            'signupConfigured' => filled($configId),
            // Only for renewing a Coexistence line, configured or not: the
            // history choices save through the same module, and Meta's half
            // simply has no button to start without a configuration id.
            'signup' => $screen === 'reconnect' ? $this->signup($configId, $canDecide) : null,
            'assistantNumber' => $assistantNumber,
            'assistantNumberLabel' => PhoneNumber::display($assistantNumber),
            'pairingMessage' => $pairingMessage,
            'pairingUrl' => $pairingUrl,
            // The same link, for a person reading this on a computer: they
            // point the handset's camera at it and land in the chat with the
            // message written. Rendered here, for the reason `pairingQr()` gives.
            'pairingUrlQr' => $withPairing && $pairingUrl ? $this->qr($pairingUrl) : null,
            'linked' => $linked,
            'linkedConnected' => $linkedConnected,
            'linkedPairing' => $linkedPairing,
            'linkedCode' => $linkedMethod === 'both'
                ? (($linkedPairingData['codeExpiresAt'] ?? 0) > now()->getTimestampMs() ? ($linkedPairingData['code'] ?? null) : null)
                : ($linkedPairing ? Cache::get(PairLinkedDevice::codeKey($linked)) : null),
            'linkedQr' => $this->pairingQr($linkedPairingData),
            'linkedOffered' => $linkedOffered,
            // Said before the pairing: "não importar" pairs without history
            // (`PairLinkedDevice::importsHistory()`, the same reading).
            'historyOff' => $decided && ! $organization->import_whatsapp_history,
            // The pairing history waits for the seller's triage, for a day.
            'linkedTriage' => $linkedConnected && $linked->triage_state === 'pending'
                && ($linked->triage_expires_at === null || $linked->triage_expires_at->isFuture()),
            // `poll-slot.js` arms itself only on pending, so the flow polls
            // exactly while a code is outstanding and stops on its own once the
            // re-render comes back paired or expired.
            'status' => $awaitingCode || $linkedPairing ? 'pending' : 'idle',
        ];
    }

    /**
     * The bar across the top of the flow: Telefone and Conexão. "Histórico"
     * appears only on `reconnect`, the one screen where the organization's
     * decision is still asked before Meta's popup — the direct connection leaves the
     * choice of chats to the seller's triage.
     *
     * @return list<array{label: string, state: string}>
     */
    private function steps(string $screen, bool $phoneDone, bool $decided, bool $canDecide, bool $lineDone): array
    {
        $connecting = in_array($screen, ['connect', 'reconnect', 'linked-pairing'], true);

        return array_values(array_filter([
            ['label' => 'Telefone', 'state' => $phoneDone ? 'done' : 'current'],
            $screen === 'reconnect' ? ['label' => 'Histórico', 'state' => match (true) {
                $decided => 'done',
                $canDecide => 'current',
                default => 'waiting',
            }] : null,
            ['label' => 'Conexão', 'state' => match (true) {
                $lineDone => 'done',
                in_array($screen, ['reconnect', 'linked-stopped', 'linked-held', 'unavailable'], true) => 'alert',
                $connecting => 'current',
                default => 'todo',
            }],
        ]));
    }

    private function pairingData(WhatsappLinkedDevice $device): array
    {
        try {
            return app(Sidecar::class)->pairingQr($device->id);
        } catch (SidecarException $e) {
            report($e);

            return [];
        }
    }

    /** Render locally: pairing credentials must never go to an external QR service. */
    private function pairingQr(array $pairing): ?string
    {
        if (blank($pairing['qr'] ?? null) || ($pairing['expiresAt'] ?? 0) <= now()->getTimestampMs()) {
            return null;
        }

        return $this->qr($pairing['qr']);
    }

    private function qr(string $payload): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(320, 24), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($payload));
    }

    /**
     * The configuration `whatsapp-signup.js` reads from the flow.
     *
     * The history endpoints travel only to whoever may decide. Without them
     * the module still runs — it guards on both keys — and nothing here could
     * change the decision anyway.
     *
     * @return array<string, mixed>
     */
    private function signup(?string $configId, bool $canDecide): array
    {
        return [
            'appId' => config('services.whatsapp.app_id'),
            'configId' => $configId,
            'graphVersion' => config('services.whatsapp.graph_version'),
            'sessionUrl' => route('whatsapp.signup.session'),
            'finishUrl' => route('whatsapp.signup.finish'),
            ...($canDecide ? [
                'historyUrl' => route('organization.history-import.update'),
                'historyStateUrl' => route('organization.history-import.show'),
            ] : []),
        ];
    }
}
