<?php

namespace App\Actions\WhatsApp;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Assistant\TransferSellerNumber;
use App\Actions\Auth\ChallengeWhatsappLogin;
use App\Actions\Auth\EndSessionsFromHandset;
use App\Actions\Onboarding\AdvanceWhatsappOnboarding;
use App\Actions\Organizations\MoveToOrganization;
use App\Actions\Organizations\RequestOrganizationMove;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\TranscribeAssistantAudio;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The inbound half of AKOP Pro's own WhatsApp number: a salesperson writing to
 * us, rather than a customer writing to a salesperson.
 *
 * Deliberately fast and deliberately stupid. It identifies the sender, stores
 * the message and queues the work — no AI, no database reads beyond the lookup.
 * The classifier costs money and seconds, and Meta expects its 200 within a few
 * seconds; running it here would also mean a model outage retries the entire
 * webhook payload, including the customer conversations that rode in with it.
 */
class RecordAssistantEvent
{
    /**
     * Commands per salesperson per day. A generous ceiling on a channel where
     * every reply is a billed Service Message and every classification is an AI
     * call — high enough that nobody using it normally will meet it, low enough
     * that a loop cannot run up a bill overnight.
     */
    private const DAILY_LIMIT = 60;

    public function __construct(
        private readonly PairSellerNumber $pairing,
        private readonly TransferSellerNumber $transfer,
        private readonly AdvanceWhatsappOnboarding $onboarding,
        private readonly ChallengeWhatsappLogin $login,
        private readonly EndSessionsFromHandset $endSessions,
        private readonly RequestOrganizationMove $requestMove,
        private readonly MoveToOrganization $move,
    ) {}

    public function handle(array $entry): void
    {
        try {
            foreach ($entry['changes'] ?? [] as $change) {
                // Only what people actually send us. `statuses` are the receipts
                // for our own notices and `smb_message_echoes` mirror what we
                // sent — reacting to either is a loop where the assistant
                // answers itself.
                if (($change['field'] ?? '') !== 'messages') {
                    continue;
                }

                foreach ($change['value']['messages'] ?? [] as $message) {
                    $this->message($message);
                }
            }
        } finally {
            // A salesperson's tenant must not leak into the next entry, which
            // may well be a different company's conversation.
            Tenancy::forget();
        }
    }

    private function message(array $message): void
    {
        $from = PhoneNumber::normalize($message['from'] ?? '');
        $messageId = $message['id'] ?? null;

        if (blank($from)) {
            return;
        }

        // Pairing is the one thing an unrecognized number may do, so it is
        // tried before the sender is known — that is the whole point of it.
        if ($code = PairSellerNumber::codeFrom($this->text($message))) {
            $this->pair($code, $from, $messageId);

            return;
        }

        // A login confirmation, tried before the sender is resolved and before
        // the classifier — for two different reasons. It has to beat the
        // classifier because "LOGIN ABC123" sent to a language model is a paid
        // call, a wrong answer, and a second factor that silently does not
        // work. A bad code gets the same silence a wrong pairing code gets, and
        // so does a good one for the hardened mode: the browser that is waiting
        // advances, and no billed message is sent, which keeps that factor free.
        // Only a good code that signs somebody in from the handset alone is
        // answered, with the link back to the site (`answer()` says why).
        if ($code = ChallengeWhatsappLogin::codeFrom($this->text($message))) {
            $this->login->confirm($code, $from);

            return;
        }

        // The lever the sign-in notice offers. Before the classifier for the
        // reason LOGIN is, and before the sender is resolved below because an
        // unknown number has to get silence here too, not a sign-up hint.
        if (EndSessionsFromHandset::matches($this->text($message))) {
            $this->endSessions->handle($from);

            return;
        }

        $seller = User::forWhatsappNumber($from);

        if (! $seller) {
            // Sign-up is the *second* thing an unrecognized number may do, next
            // to pairing — and the rule it bends is the one directly above.
            //
            // The original still stands: a blanket auto-responder is a spam
            // amplifier with our name and our quality rating on it, and anyone
            // who learned this number could make AKOP Pro emit billed messages
            // on demand. What changed is that the opening is now narrow rather
            // than absent. `AdvanceWhatsappOnboarding` answers a message
            // carrying the `ENTRAR` keyword — which arrives prefilled from a
            // `wa.me` link, so nobody types it — plus at most one throttled
            // hint per number per day, capped globally, and switchable off from
            // the environment the moment the quality rating moves.
            //
            // Everything else still gets exactly the silence it used to.
            $this->onboarding->handle($from, $this->text($message), $messageId);

            return;
        }

        Tenancy::useId($seller->organization_id);

        // Meta redelivers anything it does not get a 200 for, and a replayed
        // command is a second paid AI call answering a question already
        // answered.
        if ($messageId && AssistantMessage::where('wa_message_id', $messageId)->exists()) {
            return;
        }

        // A known number asking to join another team, or confirming that it
        // wants to. Before the classifier for the reason PAREAR and LOGIN are,
        // and recorded so the guard above catches a redelivery. A TROCAR with
        // nothing pending is ordinary text and goes on below.
        $text = $this->text($message);

        if (AdvanceWhatsappOnboarding::matches($text)) {
            $this->recordMove($seller, $text, $messageId);
            $this->requestMove->handle($seller, $text);

            return;
        }

        if (MoveToOrganization::confirms($text) && $this->move->isPending($seller)) {
            // Recorded *after*, under whoever the handset belongs to then. A
            // redelivered TROCAR resolves to the new account, in the new
            // organization, and the guard above can only see that one's rows
            // — while the unique index on `wa_message_id` sees all of them.
            $this->recordMove($this->move->handle($seller), $text, $messageId);

            return;
        }

        // The answer to a PAREAR that would take this number from this account.
        // With nothing pending it is ordinary text too.
        if (TransferSellerNumber::confirms($text) && $this->transfer->isPending($seller)) {
            $paired = $this->transfer->handle($seller, $from);

            // Moved, it is the new account's first message, as any pairing is.
            $paired
                ? $this->welcome($paired, $messageId)
                : $this->recordHandled($seller, $text, AssistantMessage::INTENT_NUMBER_TRANSFER, $messageId);

            return;
        }

        if ($this->exhausted($seller)) {
            return;
        }

        $inbound = AssistantMessage::create([
            'user_id' => $seller->id,
            'direction' => 'in',
            'content' => $this->text($message),
            'status' => 'pending',
            'wa_message_id' => $messageId,
            'metadata' => [
                'wa_type' => $message['type'] ?? null,
                ...$this->audio($message),
            ],
        ]);

        // A voice note has to be read before it can be answered, and reading it
        // is a download plus a transcription — neither of which belongs on this
        // path or in `HandleAssistantCommand`'s sixty seconds. That job writes
        // the transcript into `content` and dispatches the command job itself,
        // so from there on a spoken message is a typed one.
        blank($inbound->metadata['media']['id'] ?? null)
            ? HandleAssistantCommand::dispatch($seller->organization_id, $inbound->id)
            : TranscribeAssistantAudio::dispatch($seller->organization_id, $inbound->id);
    }

    /**
     * The handle a voice note is fetched with, and nothing else.
     *
     * Keyed on the message type rather than on the presence of a media id, the
     * same trap `RecordWhatsAppEvent::queueMediaFetch()` names: an image
     * carries an id too, and a check for the id alone would send every photo to
     * the transcription service.
     *
     * Meta's `voice` flag is not kept. It separates a recorded note from an
     * attached audio file, which is a distinction the *timeline* draws — here
     * both are somebody talking to the assistant, and both get transcribed.
     *
     * @return array<string, mixed>
     */
    private function audio(array $message): array
    {
        if (($message['type'] ?? null) !== 'audio' || blank($message['audio']['id'] ?? null)) {
            return [];
        }

        return [
            'media' => [
                'id' => $message['audio']['id'],
                'mime' => $message['audio']['mime_type'] ?? null,
            ],
            'transcription' => ['status' => 'pending'],
        ];
    }

    private function pair(string $code, string $from, ?string $messageId): void
    {
        $claimant = $this->pairing->withinAttemptLimit($from) ? $this->pairing->claimant($code) : null;

        if (! $claimant) {
            // A wrong or expired code gets the same silence an unknown number
            // gets: answering "código inválido" would confirm to a stranger
            // that this number is a live endpoint worth probing.
            Log::info('Assistant pairing attempt refused', ['from' => $from]);

            return;
        }

        $holder = User::forWhatsappNumber($from);

        // The number signs in to another account: asked, not moved.
        if ($holder && ! $holder->is($claimant)) {
            $this->askToTransfer($holder, $claimant, $code, $messageId);

            return;
        }

        if ($seller = $this->pairing->claim($code, $from)) {
            $this->welcome($seller, $messageId);
        }
    }

    private function askToTransfer(User $holder, User $claimant, string $code, ?string $messageId): void
    {
        // The code is still live after the question, so without this a
        // redelivered PAREAR would ask, and bill, again.
        $seen = $messageId && Tenancy::runFor(
            $holder->organization_id,
            fn () => AssistantMessage::where('wa_message_id', $messageId)->exists(),
        );

        if ($seen) {
            return;
        }

        $this->recordHandled($holder, PairSellerNumber::KEYWORD, AssistantMessage::INTENT_NUMBER_TRANSFER, $messageId);
        $this->transfer->ask($holder, $claimant, $code);
    }

    private function welcome(User $seller, ?string $messageId): void
    {
        Tenancy::useId($seller->organization_id);

        $inbound = AssistantMessage::create([
            'user_id' => $seller->id,
            'direction' => 'in',
            'content' => PairSellerNumber::KEYWORD,
            'intent' => AssistantMessage::INTENT_PAIRING,
            'status' => 'pending',
            'wa_message_id' => $messageId,
        ]);

        HandleAssistantCommand::dispatch($seller->organization_id, $inbound->id);
    }

    private function recordMove(User $holder, string $text, ?string $messageId): void
    {
        $this->recordHandled($holder, $text, AssistantMessage::INTENT_ORGANIZATION_MOVE, $messageId);
    }

    /**
     * A message already dealt with here, kept so a redelivery is recognised.
     */
    private function recordHandled(User $holder, string $text, string $intent, ?string $messageId): void
    {
        Tenancy::runFor($holder->organization_id, fn () => AssistantMessage::create([
            'user_id' => $holder->id,
            'direction' => 'in',
            'content' => $text,
            'intent' => $intent,
            'status' => 'done',
            'wa_message_id' => $messageId,
        ]));
    }

    /**
     * Keyed on the salesperson rather than the number, because the number is
     * what a spender would vary and the account is what pays.
     */
    private function exhausted(User $seller): bool
    {
        return RateLimiter::attempt(
            'assistant-commands:'.$seller->id,
            self::DAILY_LIMIT,
            fn () => true,
            decaySeconds: 86_400,
        ) === false;
    }

    /**
     * What the salesperson typed.
     *
     * Only text, still. A voice note leaves here with an empty `content` and a
     * media reference, and `TranscribeAssistantAudio` fills the words in — a
     * download and an AI call have no business on a path Meta expects to answer
     * within a few seconds. A photo or a sticker leaves with nothing at all,
     * and the command job says so.
     */
    private function text(array $message): string
    {
        return trim((string) ($message['text']['body'] ?? ''));
    }
}
