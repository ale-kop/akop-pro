<?php

namespace App\Actions\Deals;

use App\Actions\Assistant\NotifySeller;
use App\Enums\AssistantNotice;
use App\Models\AssistantMessage;
use App\Models\Deal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Asks one salesperson, about one negotiation, whether it closed.
 *
 * It is the only proactive message this product sends that exists to *get an
 * answer back*, and every decision here follows from that.
 *
 * **One deal per message.** "Sim" against three questions means nothing, and
 * the answer arrives as a bare word with no way to say which it belongs to. So
 * the oldest stale deal is asked about and the rest wait — a queue rather than
 * a digest.
 *
 * **The stage decides when.** `stale_after_days` is already the organization's
 * own statement of how long is too long on each step: a month in "Negociando"
 * is ordinary, a week in "Proposta enviada" is not. A stage carrying null is
 * never chased, which is what the closed steps carry.
 *
 * **Asked once, then quiet for a week.** `closing_asked_at` is the per-deal
 * half and `AssistantNotice::DealClosing`'s throttle is the per-person half.
 * Both are needed: without the first the same deal is asked about forever,
 * without the second a salesperson with a dozen stale deals is asked a dozen
 * times.
 *
 * The offer is recorded only when the message actually left. A template pending
 * Meta's approval fails the send, and marking the deal asked anyway would mute
 * it for a week over a message nobody received.
 */
class AskDealClosing
{
    /**
     * How long a deal is left alone after being asked about — answered or not.
     *
     * An ignored question and an explicit "ainda" buy the same quiet, which is
     * deliberate. Both mean "not now", and distinguishing them would be a
     * second interval nobody could explain the difference between.
     */
    public const ASK_AGAIN_DAYS = 7;

    public function __construct(
        private readonly NotifySeller $notify,
    ) {}

    /**
     * @return ?Deal the deal asked about, null when there was nothing to ask
     */
    public function handle(User $seller): ?Deal
    {
        $deal = $this->candidateFor($seller);

        if (! $deal) {
            return null;
        }

        $sent = $this->notify->handle($seller, AssistantNotice::DealClosing, [
            // Squished and not just split, exactly as the digest does it:
            // `explode(' ', ...)` leaves a newline inside a name where it was,
            // and `SendWhatsAppTemplate::sanitize()` throws on one.
            Str::squish(explode(' ', $seller->name)[0]),
            $this->label($deal),
            $deal->stage_entered_at->diffForHumans(syntax: true, parts: 1),
        ], $deal->customer_id);

        if (! $sent) {
            return null;
        }

        $deal->forceFill(['closing_asked_at' => now()])->save();

        $this->recordOffer($seller, $deal);

        return $deal;
    }

    /**
     * The deal that has been sitting still the longest.
     *
     * Public so `--dry-run` can report who would be asked without sending
     * anything — a dry run that answers "nobody, because I did not look" is
     * worse than no flag at all.
     *
     * What counts as stale is {@see Deal::scopePastItsStage()}, shared with the
     * home's questions so the two cannot disagree about what "parado" means.
     */
    public function candidateFor(User $seller): ?Deal
    {
        return $seller->deals()
            ->open()
            ->pastItsStage()
            ->where(fn (Builder $quiet) => $quiet
                ->whereNull('closing_asked_at')
                ->orWhere('closing_asked_at', '<', now()->subDays(self::ASK_AGAIN_DAYS)))
            ->with('customer:id,name')
            ->orderBy('stage_entered_at')
            ->first();
    }

    /**
     * "Plano anual — 12 pessoas (Marcos Silva)".
     *
     * The customer's name rides inside the same parameter because Meta refuses
     * a body that ends on a variable, and a fourth one would have had to sit
     * somewhere the sentence does not want it.
     */
    private function label(Deal $deal): string
    {
        return "{$deal->title} ({$deal->customer->name})";
    }

    /**
     * What makes the next inbound word an answer rather than a command.
     *
     * Written as an outbound `AssistantMessage` carrying the same `pending`
     * shape a numbered list or a draft carries, so `HandleAssistantCommand`
     * finds it in the one place it already looks — and so a question the
     * salesperson answered with something else expires on its own, because only
     * the newest outbound row is ever consulted.
     */
    private function recordOffer(User $seller, Deal $deal): void
    {
        AssistantMessage::create([
            'user_id' => $seller->id,
            'direction' => 'out',
            'content' => "O negócio {$this->label($deal)} está parado. Já fechou?",
            'status' => 'done',
            'metadata' => [
                'pending' => [
                    'kind' => AssistantMessage::OFFER_CLOSING,
                    'deal_id' => $deal->getKey(),
                    // Long enough to survive a selling day: the question arrives
                    // in the morning and is answered when somebody has a hand
                    // free, which is not the ten minutes a numbered list gets.
                    'expires_at' => now()->addDay()->toIso8601String(),
                ],
            ],
        ]);
    }
}
