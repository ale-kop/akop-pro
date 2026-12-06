<?php

namespace App\Actions\Assistant\Commands;

use App\Enums\InteractionType;
use App\Enums\RecommendationVerdict;
use App\Jobs\DeliverNextStep;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\User;
use App\Services\Customers\RecommendationService;
use App\Support\Assistant\Draft;
use App\Support\Assistant\Reply;
use App\Support\Customers\OpenDeals;
use App\Support\Customers\Recommendation;

/**
 * "O que eu faço agora com o João?"
 *
 * Two sources, in the order they deserve trust: what is on the customer's
 * agenda, and then what AKOP Pro makes of the record. A commitment someone made
 * beats a recommendation a model made, so the advice never displaces the
 * human's — it fills the space under it.
 *
 * The advice used to be `open_context.next_action`, read off whichever briefing
 * happened to exist. That field was produced unconditionally and frozen into a
 * document, so it kept answering after the conversation it described had moved
 * on — and it had no way to say that the right move was to leave the customer
 * alone. {@see RecommendationService} decides that against the current record;
 * the field itself no longer exists, because two next steps written at two
 * moments is how somebody ends up following neither.
 */
class NextStepCommand implements AssistantCommand, OffersAWrite
{
    private ?Draft $offer = null;

    public function __construct(
        private readonly RecommendationService $recommendations,
        private readonly CreateTaskCommand $tasks,
    ) {}

    /**
     * Built by the write command itself rather than assembled here, so the
     * offered draft is the same object a typed "tarefa do Marcos: …" produces —
     * same title ceiling, same date parser, same everything that happens after
     * the yes.
     */
    public function offered(): ?Draft
    {
        return $this->offer;
    }

    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $cached = $this->recommendations->cached($customer);

        if ($cached) {
            return $this->render($seller, $customer, $cached);
        }

        return $this->promise($seller, $customer);
    }

    /**
     * The whole reply, given an answer that already exists.
     *
     * Public because `DeliverNextStep` formats the late arrival with it — an
     * answer that shows up a minute after the question has to read exactly like
     * one that was ready when it was asked, offer included.
     */
    public function render(User $seller, Customer $customer, Recommendation $recommendation): string
    {
        // Events come along for free: the check constraint keeps their `done`
        // false, so "still open" needs no clause about kinds.
        $open = $customer->agendaEntries->where('done', false);

        $lines = ["*{$customer->name}*", $this->anchor($customer)];

        if ($open->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '*Na sua agenda*';
            $lines[] = Reply::bullets(
                $open->map(fn (AgendaEntry $entry) => $entry->due_date
                    ? "{$entry->title} (".($entry->completable() ? 'até ' : '').$entry->whenLabel().')'
                    : $entry->title)->all(),
            );
        }

        return Reply::compose(
            [
                ...$lines,
                '',
                ...$this->advice($customer, $recommendation, $open->isNotEmpty()),
                $this->offerTask($seller, $customer, $recommendation),
            ],
            $customer,
        );
    }

    /**
     * Says it is looking, and starts looking.
     *
     * **The reading cannot happen inline.** `HandleAssistantCommand` allows 60
     * seconds for a whole reply; a cold recommendation is the dossier (which
     * may itself spend 90 seconds bringing the conversation summary up to date)
     * plus the reading's own 45. The job times out, retries, and pays again,
     * while the salesperson watches an empty chat.
     *
     * And a miss is the *common* case rather than the edge one: the cache key
     * is a fingerprint of the customer's state, so the message that prompted
     * somebody to ask about them has already invalidated it. Which is why this
     * text has to be worth reading on its own — it names the customer, so it
     * still makes sense arriving under whatever they typed.
     */
    private function promise(User $seller, Customer $customer): string
    {
        if (! $this->recommendations->claim($customer)) {
            return "Já estou lendo o histórico do {$customer->name} — te falo em instantes.";
        }

        DeliverNextStep::dispatch($customer->organization_id, $seller->id, $customer->getKey());

        return Reply::compose([
            "*{$customer->name}*",
            $this->anchor($customer),
            '',
            'Deixa eu ler o histórico — te falo em instantes.',
        ], $customer);
    }

    /**
     * Where this customer stands, read straight out of `deals`.
     *
     * The one Live line in the reply, and the reason the rest of it is legible.
     * "⏳ Aguardando — depois do comitê na sexta" is a complete sentence and a
     * useless one to somebody carrying forty accounts: which committee, about
     * what? On a screen the deal is in a panel further down; on a phone there
     * is no further down. {@see OpenDeals}
     */
    private function anchor(Customer $customer): ?string
    {
        $label = OpenDeals::for($customer)->label();

        return $label ? "_{$label}_" : null;
    }

    /**
     * Offers to put the advice on the agenda, when there is advice to put there.
     *
     * Two conditions, and the second is the one worth stating. **Nothing is
     * offered to somebody who could not accept it**: confirming writes an
     * `AgendaEntry`, which the policy guards with `update`, while reaching this
     * reply only needed `view`. Without the check the offer would be made, the
     * yes would be answered with a 403 on a queue, and the salesperson would
     * see nothing at all.
     *
     * `CustomerPolicy` answers both abilities the same way today, so the check
     * changes nothing yet. It is here because *this* command must not be the
     * thing that assumes they are the same — the ability an offer needs is the
     * one that will be paid on the yes, not the one that got somebody here.
     */
    private function offerTask(User $seller, Customer $customer, Recommendation $recommendation): ?string
    {
        if (blank($recommendation->task) || ! $seller->can('update', $customer)) {
            return null;
        }

        $this->offer = $this->tasks->draft($customer, $recommendation->task, null);

        if (! $this->offer) {
            return null;
        }

        return "\n📝 Quer que eu anote *{$this->offer->field('title')}* na sua agenda? Responda *sim*.";
    }

    /**
     * The recommendation, rendered for a phone.
     *
     * `wait` and `not_enough` are shown as answers rather than as an empty
     * space, which is the whole point of them being verdicts. Somebody who
     * asked what to do and is told "esperar — o Marcos disse que responde depois
     * do comitê" got an answer; somebody shown nothing assumes the assistant
     * broke.
     *
     * @return array<int, string|null>
     */
    private function advice(Customer $customer, Recommendation $recommendation, bool $hasAgenda): array
    {
        $verdict = $recommendation->verdict;

        $lines = ["{$verdict->marker()} *{$verdict->label()}*"];

        if (filled($recommendation->because)) {
            $lines[] = $recommendation->because;
        }

        if (filled($recommendation->until)) {
            $lines[] = "*Aguardando:* {$recommendation->until}";
        }

        if ($verdict === RecommendationVerdict::NotEnough && ! $hasAgenda) {
            // Nothing on the agenda and nothing to advise. Said plainly, with
            // the one thing that would change the answer.
            $lines[] = 'Registre uma conversa ou abra uma negociação e eu passo a ter o que ler.';
        }

        if ($recommendation->channel) {
            $lines[] = '';
            $lines[] = "*Como abrir — {$recommendation->channel->label()}*";
            // Quoted rather than bolded: this is the line to copy and send, and
            // WhatsApp's own markup would travel with it into the customer's
            // chat if somebody pasted it whole.
            $lines[] = "\"{$recommendation->opening}\"";
            $lines[] = $this->sendLink($customer, $recommendation);
        }

        if (filled($recommendation->offer)) {
            $lines[] = '';
            $lines[] = "*O que oferecer:* {$recommendation->offer}";
        }

        if (filled($recommendation->avoid)) {
            $lines[] = "*Evitar:* {$recommendation->avoid}";
        }

        return $lines;
    }

    /**
     * The last step of the advice, as one tap.
     *
     * The reply already carries the line to send; this is what removes the
     * copy, the search for the thread and the paste in between — the three
     * steps between good advice and a message actually going out, on the one
     * surface where the salesperson is already holding the phone.
     *
     * **It opens their own WhatsApp and sends nothing**, which is the whole
     * design: a message typed in the native app stays free of Meta's Service
     * Message charge from 2026-10-01 and comes back to us as an echo anyway, so
     * the deep link buys the tap without making AKOP Pro the transport. See
     * {@see Customer::whatsappUrl()} and the README's "Replying to a customer
     * from inside AKOP Pro is not the plan".
     *
     * Only when the reading chose WhatsApp: a chat link under advice to
     * telephone moves the conversation to a channel nobody picked.
     *
     * Null is an ordinary outcome — a customer typed into the screen and never
     * messaged has no chat to open, and the quoted line above stands on its own.
     */
    private function sendLink(Customer $customer, Recommendation $recommendation): ?string
    {
        if ($recommendation->channel !== InteractionType::WhatsApp) {
            return null;
        }

        $url = $customer->whatsappUrl($recommendation->opening);

        return $url ? "📲 Abrir a conversa com esta mensagem: {$url}" : null;
    }
}
