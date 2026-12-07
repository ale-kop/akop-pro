<?php

namespace App\Jobs;

use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Enums\UsageFeature;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A line about the account itself, sent to its handset from AKOP Pro's number:
 * the reply to a `LOGIN` code, "novo acesso confirmado" after a sign-in link is
 * redeemed, the answer to `ENCERRAR`,
 * the question and answer of a change of organization, the question before a
 * number is transferred, and the notice to a handset just let go of — each metered under
 * the feature it is passed (`AccessNotice` unless told otherwise).
 *
 * The sign-in notice is what answers the weakness the handset sign-in cannot
 * design away. A relayed code — somebody persuaded to tap a prefilled `LOGIN` —
 * signs the attacker's browser in as the victim; the reply to the code lands on
 * the victim's phone the moment it is sent, with the one word that ends it. It does not
 * prevent the relay; it ends it for a victim who reads the phone.
 *
 * Free-form, because the person has just written to us and the 24h window is
 * open. Billed at the service rate, to AKOP, under its own feature so what the
 * lever costs is a line of its own on the console rather than a part of
 * "assistente — resposta".
 *
 * On the `webhooks` lane for the reason `SendOnboardingReply` is: somebody is
 * holding the phone, and on `default` this would queue behind a 220-second
 * reading — minutes in which a relayed session goes unannounced. One HTTP
 * call, so a fair neighbour there.
 */
class SendAccessNotice implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'webhooks';

    /** After every sign-in from the handset alone — the words decided with handset sign-in (README, "Signing in from the handset"). */
    public const SIGNED_IN = 'Novo acesso ao AKOP Pro confirmado agora. Não foi você? Responda ENCERRAR.';

    /**
     * The reply to a `LOGIN` code that signs somebody in from the handset — and,
     * for that sign-in, the announcement too, sent when the code is answered
     * rather than when the tab polls. The link is a `MagicLoginLink`: what brings
     * back a person whose tab sits in a browser they cannot find again.
     */
    public static function codeConfirmed(string $link): string
    {
        return "Código confirmado. A tela do AKOP Pro já vai abrir sozinha.\n"
            ."Se ela não abrir, toque para entrar: {$link}\n\n"
            .'Não foi você? Responda ENCERRAR.';
    }

    /** The answer to `ENCERRAR`. */
    public const SESSIONS_ENDED = 'Pronto: todos os acessos à sua conta no AKOP Pro foram encerrados. '
        .'Para entrar de novo, use "Entrar com WhatsApp" no site. '
        .'Se alguém te pediu para mandar um código de LOGIN, não mande: é assim que tentam entrar na sua conta.';

    /**
     * To the handset an account just let go of (`AnnounceHandsetChange`). Names
     * no account: the number may have changed hands.
     */
    public const HANDSET_CHANGED = 'Este número não entra mais na conta do AKOP Pro em que estava: '
        .'o celular dela foi trocado ou desconectado agora. Não foi você? '
        .'Se a conta tem um e-mail confirmado, use "Esqueci minha senha" no site. '
        .'Se não tem, avise já quem administra a sua equipe.';

    public int $timeout = 30;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    /**
     * A property with a default rather than a promoted one, so a job queued
     * before it existed still unserializes into the feature it meant.
     */
    public UsageFeature $feature = UsageFeature::AccessNotice;

    /**
     * A handset other than the account's current one — the one it just let go
     * of, and nothing else. Null sends to the account's own.
     */
    public ?string $to = null;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $userId,
        public readonly string $text,
        UsageFeature $feature = UsageFeature::AccessNotice,
        ?string $to = null,
    ) {
        $this->feature = $feature;
        $this->to = $to;

        $this->onQueue(self::QUEUE);
    }

    public function handle(SendWhatsAppMessage $sender): void
    {
        // The meter writes a `usage_events` row, which is under RLS.
        Tenancy::runFor($this->organizationId, fn () => $this->send($sender));
    }

    private function send(SendWhatsAppMessage $sender): void
    {
        $user = User::find($this->userId);

        // Unpaired or removed in the meantime: the handset this was meant for
        // is no longer the account's, and telling it about the account would be
        // telling a stranger.
        // `to` is the exception, and its text says nothing about the account.
        if (! $user || ($this->to === null && ! $user->hasVerifiedWhatsapp())) {
            return;
        }

        // `handle()` and not `from()`: AKOP Pro's own number, never recorded as
        // an Interaction — the hazard `SendAssistantReply` spells out.
        Measured::as($this->feature, fn () => $sender->handle(
            $this->to ?? $user->whatsapp_number,
            $this->text,
            config('services.whatsapp.assistant.phone_number_id'),
            config('services.whatsapp.assistant.token'),
        ), owner: $user->id);
    }
}
