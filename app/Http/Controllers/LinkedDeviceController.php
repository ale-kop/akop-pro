<?php

namespace App\Http\Controllers;

use App\Actions\LinkedDevice\EndLinkedDevices;
use App\Actions\LinkedDevice\PairLinkedDevice;
use App\Actions\LinkedDevice\SyncLinkedDevice;
use App\Http\Requests\LinkedDevice\StoreLinkedDeviceTriageRequest;
use App\Models\Customer;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\RiskNotice;
use App\Support\LinkedDevice\Sidecar;
use App\Support\WhatsApp\PhoneNumber;
use App\View\Components\Profile\WhatsappChannel;
use App\View\Components\Profile\WhatsappSetup;
use App\View\Components\Profile\WhatsappSetupEntry;
use Illuminate\Support\Carbon;

/**
 * The seller's own direct connection, from the setup card on the home.
 *
 * Pairing returns the card with the code or QR on it; the card then polls the
 * ordinary WhatsApp state route, and `direct:drain` is what turns it to
 * "connected" a few seconds after the phone accepts. Disconnecting ends the
 * device at once and leaves removing it from the phone to
 * `UnlinkLinkedDeviceFromPhone`, so a sidecar that is down never keeps a
 * seller connected who asked not to be.
 */
class LinkedDeviceController extends Controller
{
    public function store(User $user, PairLinkedDevice $pair)
    {
        $this->authorize('update', $user);

        // The connect action accepts the displayed notice; no client-supplied
        // number, pairing method or acknowledgement can change what is recorded.
        $pair->handle($user, RiskNotice::version(), 'both');

        return response()->json([
            'updatableSlots' => [WhatsappSetup::slot($user), WhatsappSetupEntry::slot($user)],
        ]);
    }

    /**
     * The pairing triage, for `#main-modal`. Asked of the sidecar live and
     * never stored; the seller's own, never an administrator's (the policy is
     * the account holder only).
     */
    public function triage(User $user, Sidecar $sidecar)
    {
        $this->authorize('update', $user);

        $device = WhatsappLinkedDevice::live()->where('user_id', $user->id)->where('triage_state', 'pending')->firstOrFail();
        $triage = $sidecar->triage($device->id);
        $chats = array_values(array_filter($triage['chats'] ?? [], fn (array $chat) => filled($chat['number'] ?? null)));

        // Known customers first: the screen's only sort that helps decide.
        $known = Customer::whereIn('whatsapp_number', collect($chats)->flatMap(fn ($chat) => PhoneNumber::variants($chat['number'])))
            ->pluck('whatsapp_number')
            ->all();
        $chats = collect($chats)
            ->map(fn (array $chat) => [...$chat, 'known' => collect(PhoneNumber::variants($chat['number']))->intersect($known)->isNotEmpty()])
            ->sortByDesc('known')
            ->values()
            ->all();

        return response()->json([
            'content' => view('profile.linked-device.triage', [
                'user' => $user,
                'chats' => $chats,
                // Fixed at pairing; the sidecar holds the same answer and is
                // what enforces it, whatever this form submits.
                'importsHistory' => $device->imports_history,
                'expiresAt' => isset($triage['expiresAt']) ? Carbon::createFromTimestampMs($triage['expiresAt'], config('app.timezone')) : null,
            ])->render(),
        ]);
    }

    public function storeTriage(StoreLinkedDeviceTriageRequest $request, User $user, Sidecar $sidecar, SyncLinkedDevice $sync)
    {
        $this->authorize('update', $user);

        $device = WhatsappLinkedDevice::live()->where('user_id', $user->id)->where('triage_state', 'pending')->firstOrFail();
        $result = $sidecar->submitTriage($device->id, $request->validated('personal') ?? []);
        $sync->handle($device);

        return response()->json([
            'message' => "Pronto: {$result['kept']} conversa(s) entram no AKOP Pro com o histórico; {$result['excluded']} ficaram de fora.",
            'modalIdToClose' => 'main-modal',
            'updatableSlots' => [WhatsappSetup::slot($user), WhatsappSetupEntry::slot($user)],
        ]);
    }

    public function destroy(User $user, EndLinkedDevices $end)
    {
        $this->authorize('update', $user);

        $end->forUser($user, 'unlinked_by_seller');

        return response()->json([
            'message' => 'WhatsApp desconectado. Ele sai da lista de Aparelhos conectados do seu celular em instantes.',
            'updatableSlots' => [WhatsappSetup::slot($user), WhatsappSetupEntry::slot($user), WhatsappChannel::slot($user)],
        ]);
    }
}
