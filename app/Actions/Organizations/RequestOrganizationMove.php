<?php

namespace App\Actions\Organizations;

use App\Actions\Onboarding\AdvanceWhatsappOnboarding;
use App\Enums\UsageFeature;
use App\Jobs\SendAccessNotice;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `ENTRAR`, from a number that already has an account.
 *
 * The sender is resolved before onboarding is ever reached, so without this a
 * known handset sending a team's `ENTRAR <code>` went to the assistant: no join,
 * no explanation — the door closed on exactly the person who needed it. Read by
 * the same anchored matcher as a stranger's (`AdvanceWhatsappOnboarding::matches()`),
 * ahead of the classifier.
 *
 * A bare `ENTRAR` is not a move, only a sentence saying where the account
 * already is — the sender is the person it describes, so nothing leaks. A code
 * is resolved the way a stranger's is, checked against the rule for leaving
 * (`MoveToOrganization::refusal()`), and turned into a question naming both
 * sides, which `TROCAR` answers. Nothing changes here.
 */
class RequestOrganizationMove
{
    /**
     * Replies per account per hour. Every one is a billed message from AKOP
     * Pro's number, and a handset repeating `ENTRAR <code>` must not be able to
     * make it emit them on demand. Silent past it.
     */
    private const REPLIES_PER_HOUR = 5;

    public function __construct(
        private readonly MoveToOrganization $move,
    ) {}

    public function handle(User $member, string $message): void
    {
        $allowed = RateLimiter::attempt(
            'organization-move-request:'.$member->getKey(),
            self::REPLIES_PER_HOUR,
            fn () => true,
            decaySeconds: 3600,
        );

        if ($allowed === false) {
            return;
        }

        $this->say($member, $this->answer($member, AdvanceWhatsappOnboarding::inviteCodeFrom($message)));
    }

    private function answer(User $member, ?string $code): string
    {
        $current = $this->organizationName($member);

        if ($code === null) {
            return 'Esse número já tem conta no AKOP Pro, na organização *'.$current.'*. '
                .'Para entrar na equipe de outra empresa, use o link do convite.';
        }

        $invite = OrganizationInvite::forCode($code);

        if (! $invite) {
            return 'Esse convite não está mais válido — links de equipe podem ser trocados pelo administrador. '
                .'Peça o link novo para quem te chamou.';
        }

        if ($invite->organization_id === $member->organization_id) {
            return 'Você já faz parte da equipe da *'.$current.'*.';
        }

        if ($refusal = $this->move->refusal($member)) {
            return $refusal;
        }

        $this->move->hold($member, $invite);

        $next = $invite->organization?->name;

        return 'Você já tem conta na *'.$current.'*. Entrar na equipe da *'.$next.'* tira você de lá: '
            .'o que você cadastrou na *'.$current.'* fica lá, não vai com você, e você começa do zero na *'.$next.'*. '
            .'Responda *'.MoveToOrganization::KEYWORD.'* para confirmar.';
    }

    private function organizationName(User $member): string
    {
        return Tenancy::runFor(
            $member->organization_id,
            fn () => Organization::find($member->organization_id)?->name,
        ) ?? 'sua organização';
    }

    private function say(User $member, string $text): void
    {
        SendAccessNotice::dispatch($member->organization_id, $member->getKey(), $text, UsageFeature::OrganizationMove);
    }
}
