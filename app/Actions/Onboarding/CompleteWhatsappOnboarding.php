<?php

namespace App\Actions\Onboarding;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Auth\MagicLoginLink;
use App\Actions\Organizations\CreateOrganization;
use App\Actions\Organizations\JoinOrganization;
use App\Enums\OnboardingStep;
use App\Enums\UserRole;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Models\WhatsappOnboarding;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a finished sign-up conversation into an account, and says what happens
 * next.
 *
 * The account is the handset and a name — **no password and no address**. The
 * handset is bound and verified, so the assistant answers on it from this moment,
 * and the reply carries a one-time link into the site ({@see MagicLoginLink});
 * after that, "Entrar com WhatsApp" signs the person in. A password stays
 * optional and is still only ever chosen through a signed link to a verified
 * inbox, asked for from the profile; an address is added there too, if ever.
 *
 * Every path through here leaves the tenant behind it. This runs inside
 * `ProcessWhatsAppWebhook`, whose next entry may be another company's
 * conversation entirely, and `CreateOrganization` enters a tenant as a side
 * effect of creating one.
 */
class CompleteWhatsappOnboarding
{
    public function __construct(
        private readonly CreateOrganization $createOrganization,
        private readonly JoinOrganization $joinOrganization,
        private readonly PairSellerNumber $pairing,
        private readonly MagicLoginLink $links,
    ) {}

    /**
     * @return string what to send back on WhatsApp
     */
    public function handle(WhatsappOnboarding $onboarding): string
    {
        // Idempotent: Meta redelivers, and `last_wa_message_id` catches the
        // ordinary replay, but a retry of the surrounding job after a partial
        // failure would arrive here with the row already finished. Creating a
        // second organization for one person is the worst outcome this class
        // has, so it is guarded twice.
        if ($onboarding->isComplete()) {
            return 'Sua conta já está criada. '.$this->signInLine();
        }

        try {
            return $onboarding->organization_invite_id
                ? $this->join($onboarding)
                : $this->found($onboarding);
        } catch (ValidationException $e) {
            // The link was revoked mid-conversation. Not exceptional enough to
            // fail the webhook — the person gets a sentence they can act on,
            // and the row keeps its step so they can try again.
            return collect($e->errors())->flatten()->first()
                ?? 'Não consegui concluir seu cadastro agora. Tente de novo em instantes.';
        } finally {
            Tenancy::forget();
        }
    }

    /**
     * Somebody starting a company of their own — they become its administrator.
     */
    private function found(WhatsappOnboarding $onboarding): string
    {
        // One transaction: a failure between the two must not leave an
        // organization behind with nobody in it. Enters the tenant as it
        // creates it — `organizations` is under RLS and the row has to belong
        // to the current tenant at INSERT time.
        [$organization, $user] = DB::transaction(function () use ($onboarding) {
            $organization = $this->createOrganization->handle($onboarding->name);

            $user = User::create([
                'organization_id' => $organization->id,
                'role' => UserRole::Admin->value,
                'name' => $onboarding->name,
            ]);

            return [$organization, $user];
        });

        $this->finish($onboarding, $user, $organization->id);

        return $this->foundedMessage($user);
    }

    /**
     * Somebody arriving through a team's join link.
     */
    private function join(WhatsappOnboarding $onboarding): string
    {
        // `organization_invites` is under RLS, so the tenant comes first —
        // without it `find()` returns null and a live invitation would read as
        // a revoked one. The id is on the row because `start()` stamped it when
        // the code resolved: that is the whole reason a join knows its
        // organization before it has an account in it.
        Tenancy::useId($onboarding->organization_id);

        $invite = OrganizationInvite::with('organization')
            ->find($onboarding->organization_invite_id);

        // Re-read rather than trusted: a link revoked while the conversation
        // was in progress must not still let somebody in.
        if (! $invite?->isLive()) {
            throw ValidationException::withMessages([
                'invite' => 'O convite dessa equipe foi trocado enquanto conversávamos. Peça o link novo para quem te chamou.',
            ]);
        }

        $user = $this->joinOrganization->handle($invite, $onboarding->name);

        $this->finish($onboarding, $user, $invite->organization_id);

        return $this->joinedMessage($user, $invite);
    }

    /**
     * The writes every branch shares: bind the handset, close the record.
     */
    private function finish(WhatsappOnboarding $onboarding, User $user, int $organizationId): void
    {
        // The handset is proved by the conversation itself — the same
        // possession argument pairing makes, reached by a different route. See
        // `PairSellerNumber::bind()`.
        $this->pairing->bind($user, $onboarding->whatsapp_number);

        $onboarding->forceFill([
            'step' => OnboardingStep::Completed->value,
            'organization_id' => $organizationId,
            'user_id' => $user->id,
            'completed_at' => now(),
            'invalid_answers' => 0,
        ])->save();
    }

    /**
     * The same three lines for a founder and a joiner: what to send for help,
     * the way in, and the one next step. Connecting the business line is only
     * *named* here — where to do it, and the LGPD decision that comes before
     * it, are the site's to show once the person is in, not a sign-up
     * message's to explain.
     */
    private function foundedMessage(User $user): string
    {
        return $this->welcome(
            $user,
            'Pronto, '.Str::before($user->name, ' ').'! Sua conta no AKOP Pro está criada.',
        );
    }

    private function joinedMessage(User $user, OrganizationInvite $invite): string
    {
        return $this->welcome(
            $user,
            'Pronto, '.Str::before($user->name, ' ').'! Você entrou na equipe da *'.$invite->organization?->name.'*.',
        );
    }

    private function welcome(User $user, string $greeting): string
    {
        return implode("\n\n", [
            $greeting.' Mande *AJUDA* a qualquer momento para ver o menu de ajuda.',
            'Para entrar no site agora, toque aqui (vale por '.MagicLoginLink::TTL_MINUTES.' minutos):'."\n".$this->links->issue($user),
            'Próximo passo: conectar a sua conta ao seu WhatsApp para sincronizar as mensagens com os seus clientes.',
        ]);
    }

    /**
     * How to open the site later, when the conversation is replayed after the
     * account already exists — no fresh link for a replay, which would mint a
     * credential for every redelivery.
     */
    private function signInLine(): string
    {
        return 'Para entrar no site, abra '.route('login.create').' e toque em *Entrar com WhatsApp*.';
    }
}
