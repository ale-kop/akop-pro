<?php

namespace App\Http\Controllers;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Auth\ChangePassword;
use App\Actions\Auth\RevokeSessions;
use App\Actions\Auth\SendPasswordSetupLink;
use App\Actions\Media\SyncAvatar;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\DestroyWhatsappPairingRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Http\Requests\StoreWhatsappPairingRequest;
use App\Http\Requests\UpdateWhatsappNoticesRequest;
use App\Http\Requests\UpdateWhatsappTwoFactorRequest;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\View\Components\Layouts\HeaderAvatar;
use App\View\Components\Profile\WhatsappChannel;
use App\View\Components\Profile\WhatsappSetup;
use App\View\Components\Profile\WhatsappSetupEntry;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function show(User $user, DashboardOverviewService $overview)
    {
        $this->authorize('view', $user);

        // The form's avatar reads the `media` relation. Binding returns a single
        // model, and there strict mode does not arm the lazy-loading guard
        // (CLAUDE.md): without this the extra query would go unnoticed. Same
        // reasoning for the organization's own media, read by the centered
        // brand block at the top of the page.
        $user->loadMissing(['media', 'organization.media']);

        // The WhatsApp setup opens by itself once per person: on the first
        // visit to their home. Stamped as it is offered, so a reload, a second
        // tab or another device does not open it again.
        $offerWhatsappSetup = $user->whatsapp_setup_offered_at === null;

        if ($offerWhatsappSetup) {
            $user->forceFill(['whatsapp_setup_offered_at' => now()])->save();
        }

        // The expired-connection e-mail links here with `?abrir=whatsapp`, so the
        // line's owner lands on the flow that holds "Reconectar" rather than on
        // a banner pointing at it. Nobody else reaches this page
        // (`UserPolicy::view`), so it opens only for the handset's owner.
        $reopenWhatsappSetup = request()->query('abrir') === 'whatsapp';

        return view('profile.index', [
            'user' => $user,
            'openWhatsappSetup' => $offerWhatsappSetup || $reopenWhatsappSetup,
            'organization' => $user->organization,
            'firstName' => explode(' ', $user->name)[0],
            ...$overview->forUser($user),
        ]);
    }

    /**
     * Content for `#main-modal` — "Minha conta" in the header's account
     * popover. Everything here used to sit at the top of the dashboard; it
     * moved out because editing your own account isn't an overview.
     */
    public function edit(User $user)
    {
        $this->authorize('update', $user);

        $user->loadMissing('media');

        return response()->json([
            'content' => view('profile.partials.account-edit', ['user' => $user])->render(),
        ]);
    }

    public function update(ProfileUpdateRequest $request, User $user, SyncAvatar $syncAvatar)
    {
        $this->authorize('update', $user);

        $user->update($request->safe()->only(['name']));

        $avatarChanged = $syncAvatar->handle(
            $user,
            $request->file('avatar'),
            $request->boolean('remove_avatar'),
        );

        return response()->json([
            'message' => 'Dados atualizados com sucesso.',
            'type' => 'success',
            // The avatar also appears in the header, three times over — each
            // its own HeaderAvatar slot, so a photo picked from inside the
            // account modal (which now auto-saves the moment a file is
            // chosen) updates in place instead of reloading the whole page
            // out from under an open modal.
            'updatableSlots' => $avatarChanged ? HeaderAvatar::slots($user->load('media')) : [],
        ]);
    }

    /**
     * `UserPolicy::update()` is self-only, so this is your own password and
     * nobody else's — an admin manages the team through `manage`, which does not
     * reach here.
     */
    public function updatePassword(ChangePasswordRequest $request, User $user, ChangePassword $changePassword)
    {
        $this->authorize('update', $user);

        $changePassword->handle($user, $request->validated('password'));

        return response()->json([
            'message' => 'Senha alterada. Se você estava conectado em outro navegador, precisará entrar de novo.',
            'type' => 'success',
        ]);
    }

    /**
     * "Receber link para criar senha" — for an account that signs in from its
     * handset and has none. See `SendPasswordSetupLink`.
     */
    public function sendPasswordSetupLink(User $user, SendPasswordSetupLink $sendLink)
    {
        $this->authorize('update', $user);

        $address = $sendLink->handle($user);

        return response()->json([
            'message' => 'Enviamos para '.$address.' um link para você criar sua senha.',
            'type' => 'success',
        ]);
    }

    /**
     * Issues the code the salesperson sends to AKOP Pro's WhatsApp.
     *
     * The code alone connects nothing — what pairs the number is the message
     * arriving on the webhook, which is also what proves the person holds the
     * handset. See `PairSellerNumber` for why the flow runs inbound.
     *
     * Whoever sends it signs in as this account, so an account with a password
     * confirms it first (`ConfirmsCurrentPassword`).
     */
    public function storeWhatsappPairing(StoreWhatsappPairingRequest $request, User $user, PairSellerNumber $pairing)
    {
        $this->authorize('update', $user);

        abort_if(blank(config('services.whatsapp.assistant.number')), 404);

        $pairing->issue($user);

        return response()->json([
            'updatableSlots' => [WhatsappSetup::slot($user), WhatsappSetupEntry::slot($user)],
        ]);
    }

    /**
     * Polled by `poll-slot.js` while a code is outstanding — the pairing
     * completes on Meta's webhook, so this tab has no other way to find out.
     *
     * The setup flow in #focus-modal is what polls. The card on the home behind
     * it comes along so it reads the new step when the modal closes, and the
     * account modal's card because it turns from "cadastre na Visão geral" into
     * the settings the moment the pairing lands.
     */
    public function whatsappChannel(User $user)
    {
        $this->authorize('update', $user);

        return response()->json([
            'updatableSlots' => [WhatsappSetup::slot($user), WhatsappSetupEntry::slot($user), WhatsappChannel::slot($user)],
        ]);
    }

    /**
     * The setup flow, as the content of #focus-modal — opened from the card on
     * the home. Its own GET rather than the poll's, because the modal asks for
     * `content` and the poll answers in slots.
     */
    public function whatsappSetup(User $user)
    {
        $this->authorize('update', $user);

        return response()->json([
            'content' => WhatsappSetup::slot($user)['content'],
        ]);
    }

    /**
     * The notices opt-in, on its own endpoint: being reachable and wanting to
     * be reached are two different facts, and turning notices off must not
     * cost the pairing (see `User::wantsWhatsappNotices()`).
     */
    public function updateWhatsappNotices(UpdateWhatsappNoticesRequest $request, User $user)
    {
        $this->authorize('update', $user);

        $user->update(['whatsapp_notices' => $request->boolean('whatsapp_notices')]);

        return response()->json([
            'message' => $user->whatsapp_notices
                ? 'Avisos ativados.'
                : 'Avisos desativados. Você continua podendo perguntar pelo WhatsApp.',
            'type' => 'success',
            'updatableSlots' => [WhatsappChannel::slot($user)],
        ]);
    }

    /**
     * Turns the hardened mode — password and handset — on or off.
     *
     * Its own endpoint rather than a field on the profile PATCH, for the reason
     * the notices switch next to it has one: the switch *is* the form, so
     * flipping it saves immediately. It also keeps the column out of any
     * request that carries other fields — which matters more here, because this
     * one decides whether a password on its own is enough to sign in.
     *
     * Turning it on requires a paired handset **and a password**. Without
     * either, somebody could arm a mode nothing can satisfy and lock themselves
     * out, which is the one failure this feature must not have: "Entrar com
     * WhatsApp" refuses a hardened account, so with no password there would be
     * no way in left at all.
     *
     * Turning it off takes the password (`ConfirmsCurrentPassword`): an open
     * session must not be able to drop what protects the account.
     */
    public function updateWhatsappTwoFactor(UpdateWhatsappTwoFactorRequest $request, User $user)
    {
        $this->authorize('update', $user);

        if ($request->boolean('whatsapp_two_factor') && ! $user->hasVerifiedWhatsapp()) {
            throw ValidationException::withMessages([
                'whatsapp_two_factor' => 'Conecte um número do WhatsApp antes de ligar o modo protegido.',
            ]);
        }

        if ($request->boolean('whatsapp_two_factor') && ! $user->hasPassword()) {
            throw ValidationException::withMessages([
                'whatsapp_two_factor' => 'Crie uma senha antes de ligar o modo protegido — ele pede senha e celular. O link para criá-la fica em Senha, em Sua conta.',
            ]);
        }

        $user->update(['whatsapp_two_factor' => $request->boolean('whatsapp_two_factor')]);

        return response()->json([
            'message' => $user->whatsapp_two_factor
                ? 'Modo protegido ligado: entrar no site pede sua senha e uma confirmação aqui pelo WhatsApp.'
                : 'Modo protegido desligado.',
            'title' => 'WhatsApp',
            'updatableSlots' => [WhatsappChannel::slot($user)],
        ]);
    }

    public function destroyWhatsappPairing(DestroyWhatsappPairingRequest $request, User $user, PairSellerNumber $pairing)
    {
        $this->authorize('update', $user);

        if (! $user->hasWayInWithoutHandset()) {
            throw ValidationException::withMessages([
                'whatsapp' => 'Sem senha nem e-mail confirmado, este número é a única forma de entrar na sua conta. Crie uma senha (em Senha, em Sua conta) ou confirme um e-mail antes de desconectar.',
            ]);
        }

        $pairing->forget($user);

        return response()->json([
            'message' => 'WhatsApp desconectado. Se você estava conectado em outro navegador, precisará entrar de novo.',
            'type' => 'success',
            // The home behind the modal reopens step 1 of its setup card.
            'updatableSlots' => [WhatsappChannel::slot($user), WhatsappSetup::slot($user), WhatsappSetupEntry::slot($user)],
        ]);
    }

    /**
     * "Sair dos outros dispositivos" — the notebook left open, or a session
     * somebody else opened. The one trigger of `RevokeSessions` that is nothing
     * but the lever, and the only one an account without a password has from
     * the web.
     */
    public function destroySessions(User $user, RevokeSessions $revokeSessions)
    {
        $this->authorize('update', $user);

        $revokeSessions->exceptThisBrowser($user);

        return response()->json([
            'message' => 'Pronto. Os outros navegadores vão precisar entrar de novo.',
            'type' => 'success',
        ]);
    }
}
