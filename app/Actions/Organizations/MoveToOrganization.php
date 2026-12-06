<?php

namespace App\Actions\Organizations;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Auth\RevokeSessions;
use App\Enums\UsageFeature;
use App\Jobs\SendAccessNotice;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * `TROCAR`: a person with an account moves to another organization's team.
 *
 * The model is flat — one person, one organization — so a person who signed up
 * to try it, or by mistake, and is then invited to a real team has no way in:
 * their handset already resolves to the old account. `RequestOrganizationMove`
 * asks, and holds the request; this carries it out once the person confirms.
 *
 * **Join first, remove second.** The new account is created and the handset
 * bound to it (taken from the old row by `PairSellerNumber::bind()`) before the
 * old row is retired. If the second half fails the person has two accounts and
 * the handset on the new one — never zero; the reverse order fails into a
 * person with no way in at all.
 *
 * What goes along is the name and the handset. Not the data — customers, agenda
 * and history stay in the old organization, which is left standing — and not the
 * password, the hardened mode, the address or the role: the new account starts
 * handset-only, as a salesperson, and the address can be added and verified
 * again. Everything the old row's sessions and tokens held ends.
 *
 * Two tenants, entered one after the other with `Tenancy::runFor()`; this runs in
 * the webhook, whose own tenant is the sender's old organization.
 */
class MoveToOrganization
{
    public const KEYWORD = 'TROCAR';

    public const PENDING_TTL_MINUTES = 10;

    public function __construct(
        private readonly JoinOrganization $join,
        private readonly PairSellerNumber $pairing,
        private readonly RemoveMember $remove,
        private readonly RevokeSessions $revokeSessions,
    ) {}

    /**
     * Anchored to the whole message, and only the word: a bare "sim" is not
     * accepted, because a step that cannot be undone from the handset does not
     * borrow the word that confirms a draft.
     */
    public static function confirms(string $message): bool
    {
        return preg_match('/^\s*'.self::KEYWORD.'\s*$/iu', $message) === 1;
    }

    /**
     * Holds the request for ten minutes, one per person: asking again replaces
     * it.
     */
    public function hold(User $member, OrganizationInvite $invite): void
    {
        Cache::put(self::pendingKey($member), [
            'invite_id' => $invite->getKey(),
            'organization_id' => $invite->organization_id,
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));
    }

    /**
     * Whether `TROCAR` means anything for this person right now. When it does
     * not, it is ordinary text and takes the ordinary path.
     */
    public function isPending(User $member): bool
    {
        return Cache::has(self::pendingKey($member));
    }

    /**
     * The rule for leaving, as one sentence: after the move, the old
     * organization is either empty or still has an administrator. So a
     * salesperson may go, an administrator may go if another remains, and the
     * only member may go. Two refusals beside it, both about a Meta connection
     * left with nobody behind it — recording customers' traffic into an
     * organization nobody opens, with token alerts that reach nobody.
     *
     * @return string|null why the person may not leave, or null when they may
     */
    public function refusal(User $member): ?string
    {
        return Tenancy::runFor($member->organization_id, function () use ($member) {
            $name = Organization::find($member->organization_id)?->name ?? 'sua organização';
            $others = User::whereKeyNot($member->getKey())->exists();

            if ($member->isAdmin() && $others && ! User::admins()->whereKeyNot($member->getKey())->exists()) {
                return 'Você é a única pessoa administradora da *'.$name.'*, que tem outras pessoas na equipe. '
                    .'Passe a administração para alguém antes de sair.';
            }

            // Their login handset *is* the line, so it would stay in the old
            // WABA recording customers for somebody who now signs in elsewhere.
            $ownsALine = WhatsappNumber::where('user_id', $member->getKey())->exists();

            if ($ownsALine || (! $others && WhatsappAccount::exists())) {
                return 'Desconecte o WhatsApp da *'.$name.'* antes de trocar.';
            }

            return null;
        });
    }

    /**
     * Carries out the request, if there is one. `Cache::pull()` first, so a
     * redelivered `TROCAR` cannot run it twice — the webhook's `wa_message_id`
     * guard is the second line.
     *
     * @return User the account the handset belongs to now — the new one after a
     *              move, the same one otherwise. The webhook records the message
     *              there, because that is where a redelivery will look.
     */
    public function handle(User $member): User
    {
        $pending = Cache::pull(self::pendingKey($member));

        if (! is_array($pending)) {
            return $member;
        }

        // Re-read, not trusted from the question ten minutes ago: an
        // administrator may have been demoted, a line connected.
        if ($refusal = $this->refusal($member)) {
            $this->say($member, $refusal);

            return $member;
        }

        try {
            $joined = $this->join($member, $pending);
        } catch (Throwable $e) {
            // Nothing has changed yet — the old account is untouched, which is
            // exactly why the join comes first.
            report($e);
            $this->say($member, 'Não consegui fazer a troca agora — nada mudou na sua conta. Mande o convite de novo para tentar outra vez.');

            return $member;
        }

        if ($joined === null) {
            $this->say($member, 'O convite dessa equipe foi trocado enquanto isso. Peça o link novo para quem te chamou.');

            return $member;
        }

        [$newMember, $organizationName] = $joined;

        $this->retire($member);

        $this->say($newMember, 'Pronto: agora você faz parte da equipe da *'.$organizationName.'*. '
            .'Para entrar no site, use "Entrar com WhatsApp".');

        return $newMember;
    }

    /**
     * The first half: the new account, with the handset taken from the old one.
     *
     * @return array{0: User, 1: string|null}|null null when the link died meanwhile
     */
    private function join(User $member, array $pending): ?array
    {
        return Tenancy::runFor($pending['organization_id'], function () use ($pending, $member) {
            // Re-read too: a link replaced during the ten minutes must not
            // still work.
            $invite = OrganizationInvite::with('organization')->find($pending['invite_id']);

            if (! $invite?->isLive()) {
                return null;
            }

            $newMember = $this->join->handle($invite, $member->name);

            $this->pairing->bind($newMember, $member->whatsapp_number, previousAccount: $member);

            return [$newMember, $invite->organization?->name];
        });
    }

    /**
     * The second half. A failure here leaves the person with two accounts and
     * the handset on the new one, which is the failure this order chooses — so
     * it is reported rather than allowed to undo the half that worked.
     */
    private function retire(User $member): void
    {
        try {
            Tenancy::runFor($member->organization_id, function () use ($member) {
                $old = User::findOrFail($member->getKey());

                $this->revokeSessions->handle($old);

                User::whereKeyNot($old->getKey())->exists()
                    ? $this->remove->handle($old)
                    : $this->remove->retireLastMember($old);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function say(User $member, string $text): void
    {
        SendAccessNotice::dispatch($member->organization_id, $member->getKey(), $text, UsageFeature::OrganizationMove);
    }

    private static function pendingKey(User $member): string
    {
        return 'organization-move:'.$member->getKey();
    }
}
