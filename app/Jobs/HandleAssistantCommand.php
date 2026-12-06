<?php

namespace App\Jobs;

use App\Actions\Agenda\CompleteAgendaEntry;
use App\Actions\Assistant\Commands\ChangesARecord;
use App\Actions\Assistant\Commands\OffersAChoice;
use App\Actions\Assistant\Commands\OffersAWrite;
use App\Actions\Assistant\ResolveCustomer;
use App\Actions\Assistant\SendAssistantReply;
use App\Enums\AssistantIntent;
use App\Enums\DealStatus;
use App\Enums\DealValueSource;
use App\Models\AgendaEntry;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\User;
use App\Services\Assistant\IntentClassifier;
use App\Support\Assistant\Answer;
use App\Support\Assistant\CommandRegistry;
use App\Support\Assistant\Draft;
use App\Support\Assistant\Money;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Understanding;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Answers one message a salesperson sent to AKOP Pro's WhatsApp.
 *
 * A job of its own, and not part of the webhook, for a reason worth keeping:
 * `ProcessWhatsAppWebhook` has `tries = 3`, so classifying inline would mean a
 * model hiccup replays the whole webhook payload — including the customer
 * conversations that arrived in the same delivery.
 *
 * The order inside is the design. Pending choice first (a bare "2" is an answer
 * to a question we asked, not a new command), then the shortcut table, then the
 * model. Each step that avoids the model saves a paid call and a few seconds of
 * somebody standing in a corridor.
 *
 * A spoken message never reaches here as audio: `TranscribeAssistantAudio` has
 * already written the words into `content`, so it goes down this same ladder
 * with nothing below knowing the difference. What is left arriving empty is a
 * photo, a sticker, or an audio nothing could be made out of.
 *
 * Writing slots into that same order rather than beside it. A draft awaiting a
 * yes is read before the numbered list, which is read before the model, for one
 * reason repeated three times: a bare "sim" means something here, and a message
 * that already means something must never be sent to a model that would invent
 * a second meaning for it.
 *
 * What the classifier structurally cannot do is read the *previous* message: it
 * is handed one string at a time, on purpose (see `IntentClassifier`). So the
 * two things a follow-up leaves out — "manda do João também" omits the intent,
 * "e o telefone?" omits the customer — are filled in here, in PHP, from the
 * subject stored on the last reply. Deterministic and expiring, rather than
 * shown to a model that would then be reading customer-authored text from
 * earlier turns as well.
 */
class HandleAssistantCommand implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 3;

    /**
     * How long a numbered list stays answerable. Long enough to read it and
     * type a digit; short enough that "2" tomorrow morning is understood as a
     * new question rather than an answer to a forgotten one.
     */
    private const CHOICE_TTL_MINUTES = 10;

    /**
     * A yes, and a no, to a draft.
     *
     * Deliberately small and deliberately without digits: the reply asks for
     * *sim* or *não* in those words, and anything else is treated as a new
     * command — which drops the offer, exactly as answering a numbered list
     * with a sentence drops that one.
     *
     * `cancelar` is the collision worth knowing about. It is already a
     * whole-message synonym for `parar`, which silences the proactive notices —
     * but this check runs first, so with a draft pending it drops the draft
     * instead. That is the right precedence (nobody typing "cancelar" into a
     * confirmation means "stop the 08:00 digest") and it is invisible in the
     * shortcut table, which is why `AssistantWriteTest` names it.
     */
    /**
     * How much of a transcript is echoed back above the answer. Long enough to
     * recognize what was heard, short enough to stay one glance.
     */
    private const ECHO_LENGTH = 160;

    private const CONFIRMATIONS = [
        'sim', 's', 'ok', 'okay', 'isso', 'isso mesmo', 'pode', 'pode ser',
        'confirma', 'confirmar', 'manda', 'beleza', 'blz',
    ];

    /**
     * A negotiation that has not closed either way — the third answer, and the
     * only one that changes nothing but the clock.
     *
     * Checked **before** the refusals below, and the order is load-bearing even
     * though the comparison is an exact match today: "ainda nao" reads as a
     * refusal to any implementation that ever moves to `str_contains`, and
     * losing a live deal because somebody said "not yet" is the worst outcome
     * this feature can produce.
     */
    private const STILL_OPEN = [
        'ainda', 'ainda nao', 'em aberto', 'seguindo', 'andando', 'em andamento',
        'nao fechou ainda', 'continua', 'segue',
    ];

    private const REFUSALS = [
        'nao', 'n', 'deixa', 'deixa pra la', 'cancela', 'cancelar', 'esquece',
        'nao era isso', 'errado',
    ];

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $assistantMessageId,
    ) {}

    public function handle(
        IntentClassifier $classifier,
        CommandRegistry $registry,
        ResolveCustomer $resolver,
        SendAssistantReply $replier,
        CompleteAgendaEntry $completer,
    ): void {
        Tenancy::runFor(
            $this->organizationId,
            fn () => $this->run($classifier, $registry, $resolver, $replier, $completer),
        );
    }

    public function failed(Throwable $exception): void
    {
        // Marking it failed is an UPDATE, filtered by the policy exactly
        // like everything else — hence the tenant here too.
        Tenancy::runFor(
            $this->organizationId,
            fn () => AssistantMessage::where('id', $this->assistantMessageId)->update(['status' => 'failed']),
        );
    }

    private function run(
        IntentClassifier $classifier,
        CommandRegistry $registry,
        ResolveCustomer $resolver,
        SendAssistantReply $replier,
        CompleteAgendaEntry $completer,
    ): void {
        // Explicit eager load: a single-row fetch does not arm strict mode
        // (CLAUDE.md), so a missing with() here lazy-loads in silence on a path
        // with no request to notice it.
        $inbound = AssistantMessage::with('user')->find($this->assistantMessageId);

        if (! $inbound?->user || $inbound->status !== 'pending') {
            return;
        }

        $inbound->update(['status' => 'processing']);

        // The seller who wrote is who asked: every call this answer makes is
        // theirs, and so is every job a command dispatches from here, which
        // carries the name in its payload (`Measured::carryIntoJobs()` is the
        // same idea for a signed-in request).
        Measured::by($inbound->user_id, fn () => $this->respond($inbound, $replier, $classifier, $registry, $resolver, $completer));
    }

    private function respond(
        AssistantMessage $inbound,
        SendAssistantReply $replier,
        IntentClassifier $classifier,
        CommandRegistry $registry,
        ResolveCustomer $resolver,
        CompleteAgendaEntry $completer,
    ): void {
        $reply = $this->answer($inbound, $classifier, $registry, $resolver, $completer);

        // No re-assert of the tenant here any more, and that is load-bearing
        // rather than tidying. A command is allowed to dispatch work —
        // NextStepCommand chains a delivery — and a job that runs inline (the
        // `sync` connection, or a `runNow()`-style helper) used to clear the
        // tenant in its own `finally` on the way out, leaving this reply to be
        // written with no tenant and refused by the policy, *after* the
        // salesperson had already been told something was coming. `runFor`
        // restores what it found instead of clearing, so the nesting holds.
        $this->send($replier, $inbound, $reply);
    }

    private function answer(
        AssistantMessage $inbound,
        IntentClassifier $classifier,
        CommandRegistry $registry,
        ResolveCustomer $resolver,
        CompleteAgendaEntry $completer,
    ): Answer {
        $seller = $inbound->user;

        // The pairing message is not a question — it already did its work in
        // RecordAssistantEvent, and this is the welcome.
        if ($inbound->intent === AssistantMessage::INTENT_PAIRING) {
            return new Answer($this->welcome($seller, $registry), AssistantIntent::Help);
        }

        // A yes or a no to a draft we stated back. First of all the steps,
        // because "sim" on its own means exactly one thing here and nothing at
        // all to a classifier.
        if ($answered = $this->answeredPendingWrite($seller, $inbound->content, $registry)) {
            return $answered;
        }

        // The price for a deal just closed as won. Before the closing check
        // below because it is the newer question of the two, and a bare "12
        // mil" means nothing to a classifier.
        if ($priced = $this->answeredPendingDealValue($seller, $inbound->content)) {
            return $priced;
        }

        // "Sim" to a question about a negotiation we asked about first. Same
        // slot and the same reason as the draft above — with the difference
        // that nobody asked for this conversation, so the answer is the only
        // thing that makes the question worth having sent.
        if ($answered = $this->answeredPendingClosing($seller, $inbound->content)) {
            return $answered;
        }

        // A number against the list `concluir` printed. Before the customer
        // list below only for readability — the two cannot both match, because
        // each reads its own offer kind off the same newest reply.
        if ($ticked = $this->answeredPendingCompletion($seller, $inbound->content, $completer)) {
            return $ticked;
        }

        // A reply to a numbered list we sent. Checked before the classifier so
        // a bare "2" is never handed to a model that would invent a meaning.
        if ($chosen = $this->chosenFromPendingList($seller, $inbound->content)) {
            [$understanding, $customer] = $chosen;

            return $this->answerFor($seller, $understanding, $customer, $registry);
        }

        // No words in it. A voice note arrives here already transcribed, so
        // what is left is an audio nothing could be made out of, or a photo or
        // a sticker, which carry none to begin with. Answered rather than
        // ignored, because silence from a bot reads as broken.
        if (blank($inbound->content)) {
            return new Answer($this->nothingToRead($inbound), AssistantIntent::Help);
        }

        $understanding = $classifier->classify($inbound->content);

        // A spoken write is never committed without asking, however cleanly the
        // grammar read it — see `Understanding::spoken()`. Reads are left alone:
        // the point of the fast path is that "tel do João" is answered without
        // a paid call, and mishearing one costs a second question.
        if ($this->spoken($inbound) && $understanding->intent->writes()) {
            $understanding = $understanding->spoken();
        }

        // The two lookups below are mutually exclusive — the first needs a name,
        // the second needs none — so a message that carries nothing over, which
        // is most of them, never pays for the query.

        // "Manda do João também." The message names somebody but says nothing
        // about what to send, so the classifier lands on help — correctly, since
        // in isolation that message means nothing. What it is missing is the
        // previous question, and that is here.
        if ($understanding->intent === AssistantIntent::Help
            && filled($understanding->customerName)
            && $subject = $this->lastSubject($seller)) {
            // Never a write. Inheriting "briefing" from the previous turn costs
            // a wrong answer at worst; inheriting "tarefa" would mean the thing
            // that changes a record was never actually asked for in the message
            // that changed it.
            $understanding = $subject['intent']->writes()
                ? $understanding
                : $understanding->withIntent($subject['intent']);
        }

        if (! $understanding->intent->needsCustomer()) {
            $command = $registry->for($understanding->intent);

            $text = $command->handle($seller, null, $understanding->payload);

            // Two things a customerless read may leave behind, both read off
            // the instance the container just handed out. `concluir` is the one
            // command that produces either: a numbered list waiting for a digit,
            // or — when the words named exactly one entry — the entry it just
            // ticked off, which `desfazer` has to be able to reach.
            return new Answer(
                $text,
                $understanding->intent,
                pending: $command instanceof OffersAChoice ? $command->offered() : null,
                wrote: $command instanceof ChangesARecord ? $command->wrote()?->record() : null,
            );
        }

        // "E o telefone?", or a bare "br". The mode is new, the customer is the
        // one we were already talking about.
        if (blank($understanding->customerName) && $subject = $this->lastSubject($seller)) {
            return $this->answerFor($seller, $understanding, $subject['customer'], $registry);
        }

        return $this->answerAboutCustomer($seller, $understanding, $registry, $resolver);
    }

    /**
     * The fork between reading and writing, and the one place the policy is
     * consulted for either.
     *
     * Every path that ends up with a customer comes through here — the resolved
     * name, the carried subject, the numbered list — so an ability check added
     * to one of them cannot be missing from the other two.
     */
    private function answerFor(
        User $seller,
        Understanding $understanding,
        Customer $customer,
        CommandRegistry $registry,
    ): Answer {
        $customer = $this->authorized($seller, $customer, $understanding->intent);

        if (! $understanding->intent->writes()) {
            $command = $registry->for($understanding->intent);

            // Every read is handed what was typed; most ignore it. A question
            // is the sentence itself, and an agenda is the day somebody asked
            // about.
            $text = $command->handle($seller, $customer, $understanding->payload);

            // A read may end by offering to write something — the
            // recommendation offers its own advice as a task. The offer is an
            // ordinary draft awaiting an ordinary yes, so nothing below this
            // line knows it came from a read.
            $offered = $command instanceof OffersAWrite ? $command->offered() : null;

            return new Answer(
                $text,
                $understanding->intent,
                pending: $offered?->toOffer(),
                customer: $customer,
            );
        }

        $writer = $registry->writer($understanding->intent);
        $draft = $writer->draft($customer, $understanding->payload, $understanding->hint);

        // A command word with nothing usable after it. Answered with the shape
        // that works rather than with the menu, which would drop them back at
        // the start of something they had nearly finished typing.
        if (! $draft) {
            return new Answer($writer->missing($customer), $understanding->intent, customer: $customer);
        }

        // Nothing interpreted this message — `Shortcuts` matched a fixed word
        // and PHP read the rest — so there is nothing to have misread, and
        // asking would be ceremony. `desfazer` is the safety net either way.
        if ($understanding->deterministic) {
            return $this->commit($seller, $customer, $draft, $registry);
        }

        return new Answer(
            $writer->preview($customer, $draft),
            $understanding->intent,
            pending: $draft->toOffer(),
            customer: $customer,
        );
    }

    private function commit(User $seller, Customer $customer, Draft $draft, CommandRegistry $registry): Answer
    {
        $written = $registry->writer($draft->intent)->commit($seller, $customer, $draft);

        return new Answer(
            $written->text,
            $draft->intent,
            customer: $customer,
            wrote: $written->record(),
        );
    }

    /**
     * Reads a bare "sim" against the draft we last stated back.
     *
     * Null means this was not an answer to it at all, and the message goes on
     * to be treated as a new command — which is what drops the offer, since the
     * reply to that command becomes the newest row.
     */
    private function answeredPendingWrite(User $seller, string $content, CommandRegistry $registry): ?Answer
    {
        $offer = AssistantMessage::lastPendingWriteFor($seller)?->pendingWrite();

        if (! $offer) {
            return null;
        }

        $intent = AssistantIntent::tryFrom($offer['intent']);
        $answer = Str::of($content)->ascii()->lower()->trim(" \t\n\r\0\x0B?!.,;:")->squish()->value();

        if (in_array($answer, self::REFUSALS, true)) {
            return new Answer('Ok, não registrei nada.', $intent);
        }

        if (! in_array($answer, self::CONFIRMATIONS, true)) {
            return null;
        }

        $draft = Draft::fromArray($offer['draft']);

        // Re-read inside the tenant rather than trusted from the stored id, for
        // the same reason a numbered list is: minutes passed, and the customer
        // may have been deleted or reassigned since the question was asked.
        $customer = $draft ? Customer::find($draft->customerId) : null;

        if (! $draft || ! $customer) {
            return new Answer('Esse cliente já não está mais aqui — não registrei nada.', $intent);
        }

        return $this->commit(
            $seller,
            $this->authorized($seller, $customer, $draft->intent),
            $draft,
            $registry,
        );
    }

    /**
     * "Por quanto?", answered.
     *
     * The figure is parsed by {@see Money} and never by a model, for every
     * reason `Moment` gives about dates — with the extra one that a wrong
     * number looks exactly like a right one on a dashboard. Anything Money
     * cannot read with certainty answers null here too, and the message goes on
     * to the ordinary flow: somebody who replied with a question instead of a
     * price gets their question answered.
     *
     * Recorded as `Informed`, which is the whole point of asking. It is the
     * only path in the application that turns a proposal into a figure a
     * pipeline total may add up.
     */
    private function answeredPendingDealValue(User $seller, string $content): ?Answer
    {
        $offer = AssistantMessage::lastPendingDealValueFor($seller)?->pendingDealValue();

        if (! $offer) {
            return null;
        }

        $answer = Str::of($content)->ascii()->lower()->trim(" \t\n\r\0\x0B?!.,;:")->squish()->value();

        // A refusal is an answer to this question, not a message that wandered
        // in: "não sei" would otherwise reach the classifier and come back as
        // the help menu, which reads as the assistant having forgotten what it
        // just asked.
        if (in_array($answer, self::REFUSALS, true) || in_array($answer, self::STILL_OPEN, true)) {
            return new Answer('Ok, deixei sem valor. Dá para preencher na tela do cliente.', AssistantIntent::Help);
        }

        $cents = Money::parse($content);

        if (! $cents) {
            return null;
        }

        $deal = Deal::find($offer['deal_id']);

        if (! $deal) {
            return new Answer('Esse negócio já não está mais aqui.', AssistantIntent::Help);
        }

        $deal->priceAt($cents, DealValueSource::Informed);

        return new Answer(
            'Anotado: R$ '.number_format($cents / 100, 2, ',', '.')." em {$deal->title}.",
            AssistantIntent::Help,
        );
    }

    /**
     * A bare number against the list `concluir` printed.
     *
     * The one write on this channel that never passes through a draft, and the
     * reason is that nothing is being interpreted: the salesperson is choosing
     * from options this assistant printed a moment ago, by position. Stating
     * that back for a yes would be asking somebody to confirm the answer they
     * just gave.
     *
     * Everything that makes it safe lives in {@see CompleteAgendaEntry} — the
     * entry is re-read inside the tenant rather than trusted from the stored id,
     * and the policy is checked against its own customer, because nothing on
     * this path resolved a customer from a name.
     *
     * Anything that is not a plain number in range falls through and is treated
     * as a new command, which drops the list — the same rule the customer list
     * below follows, and for the same reason: somebody who typed a sentence has
     * moved on from the question.
     */
    private function answeredPendingCompletion(
        User $seller,
        string $content,
        CompleteAgendaEntry $completer,
    ): ?Answer {
        $offer = AssistantMessage::lastPendingCompletionFor($seller)?->pendingCompletion();

        if (! $offer || ! preg_match('/^\s*(\d{1,2})\s*$/', $content, $matches)) {
            return null;
        }

        $entryId = $offer['entries'][((int) $matches[1]) - 1] ?? null;

        if (! $entryId) {
            return null;
        }

        // Explicit eager load: a single-row fetch does not arm strict mode, so
        // the policy check below would otherwise lazy-load on a queue.
        $entry = AgendaEntry::with('customer')->find($entryId);

        if (! $entry) {
            return new Answer('Essa já não está aqui.', AssistantIntent::CompleteTask);
        }

        $written = $completer->handle($seller, $entry);

        return new Answer(
            $written?->text ?? 'Essa já não está em aberto.',
            AssistantIntent::CompleteTask,
            wrote: $written?->record(),
        );
    }

    /**
     * Sim, não or ainda, against the negotiation the assistant asked about.
     *
     * Deterministic on purpose, and the strongest case in the app for it: this
     * is a question *we* sent, the three answers are printed in the template
     * body, and handing "sim" to a classifier would pay for a model call to
     * re-decide something the message itself already defined.
     *
     * The deal is re-read inside the tenant rather than trusted from the stored
     * id, for the same reason a numbered list is: a day passed, and it may have
     * been deleted or already closed from the screen since.
     */
    private function answeredPendingClosing(User $seller, string $content): ?Answer
    {
        $offer = AssistantMessage::lastPendingClosingFor($seller)?->pendingClosing();

        if (! $offer) {
            return null;
        }

        $answer = Str::of($content)->ascii()->lower()->trim(" \t\n\r\0\x0B?!.,;:")->squish()->value();

        $status = match (true) {
            in_array($answer, self::STILL_OPEN, true) => DealStatus::Open,
            in_array($answer, self::CONFIRMATIONS, true) => DealStatus::Won,
            in_array($answer, self::REFUSALS, true) => DealStatus::Lost,
            default => null,
        };

        if (! $status) {
            return null;
        }

        $deal = Deal::with('customer:id,name')->find($offer['deal_id']);

        if (! $deal) {
            return new Answer('Esse negócio já não está mais aqui.', AssistantIntent::Help);
        }

        // "Ainda" moves nothing. The deal is already open, and re-filing it on
        // the open stage would restart `stage_entered_at` — telling every later
        // staleness read that a deal parked for two months arrived yesterday.
        // The quiet week it buys is `closing_asked_at`, which was written when
        // the question went out.
        if ($status === DealStatus::Open) {
            return new Answer("Ok, deixei {$deal->title} em aberto. Pergunto de novo daqui a uma semana.", AssistantIntent::Help);
        }

        $deal->moveTo(DealStage::requireFor($status));

        if ($status === DealStatus::Lost) {
            return new Answer("Ok, marquei {$deal->title} como não concretizado.", AssistantIntent::Help);
        }

        // Won, and asked about — never *blocked* on — the value.
        //
        // The screen may gate it, because somebody dragging a card to "Sucesso"
        // is right there with a field in front of them. Over WhatsApp holding
        // the close hostage to a second answer would defeat the whole point: a
        // person who does not reply leaves the deal open, and the pipeline goes
        // on lying. So the outcome is recorded first and the figure is a
        // follow-up — which is also the moment somebody is most willing to give
        // it, having just won.
        if ($deal->hasStatedValue()) {
            return new Answer("Fechado! Marquei {$deal->title} como ganho. 🎉", AssistantIntent::Help);
        }

        return new Answer(
            "Fechado! Marquei {$deal->title} como ganho. 🎉 Por quanto?",
            AssistantIntent::Help,
            pending: [
                'kind' => AssistantMessage::OFFER_DEAL_VALUE,
                'deal_id' => $deal->getKey(),
                'expires_at' => now()->addDay()->toIso8601String(),
            ],
        );
    }

    /**
     * The customer this thread has been about, if that is still current.
     *
     * Re-read inside the tenant rather than trusted from the stored id, for the
     * same reason `chosenFromPendingList()` re-reads: minutes passed, and the
     * customer may have been deleted or reassigned since. An intent that no
     * longer exists, or one that never needed a customer, leaves no subject.
     *
     * @return array{intent: AssistantIntent, customer: Customer}|null
     */
    private function lastSubject(User $seller): ?array
    {
        $subject = AssistantMessage::lastSubjectFor($seller);

        $intent = $subject ? AssistantIntent::tryFrom($subject['intent']) : null;

        if (! $intent?->needsCustomer()) {
            return null;
        }

        $customer = Customer::find($subject['customer_id']);

        return $customer
            ? ['intent' => $intent, 'customer' => $this->authorized($seller, $customer, $intent)]
            : null;
    }

    private function answerAboutCustomer(
        User $seller,
        Understanding $understanding,
        CommandRegistry $registry,
        ResolveCustomer $resolver,
    ): Answer {
        $name = $understanding->customerName;
        $intent = $understanding->intent;

        if (blank($name)) {
            return new Answer('De qual cliente? Me manda o nome que eu busco.', $intent);
        }

        $found = $resolver->handle($seller, $name);

        if ($found->isEmpty()) {
            return new Answer(
                "Não achei ninguém com o nome \"{$name}\". Me manda como está cadastrado no AKOP Pro.",
                $intent,
            );
        }

        if ($found->count() > 1) {
            return $this->askWhichOne($understanding, $found);
        }

        return $this->answerFor($seller, $understanding, $found->first(), $registry);
    }

    /**
     * Several people match the name, so the write waits on a number.
     *
     * The draft is deliberately *not* built yet — it needs a customer id — so
     * what the offer carries is the raw payload, ready to be read the same way
     * whichever row gets picked. `deterministic` travels with it for the same
     * reason it exists at all: a write typed in the grammar should not turn
     * into two questions just because two customers share a first name.
     *
     * @param  Collection<int, Customer>  $found
     */
    private function askWhichOne(Understanding $understanding, Collection $found): Answer
    {
        $options = $found->values()->map(
            fn (Customer $customer, int $index) => ($index + 1).'. '.$customer->name,
        );

        return new Answer(
            Reply::compose([
                'Achei mais de um. Qual deles?',
                '',
                $options->implode("\n"),
                '',
                'Responda só o número.',
            ]),
            $understanding->intent,
            pending: array_filter([
                'kind' => AssistantMessage::OFFER_CHOICE,
                'intent' => $understanding->intent->value,
                'candidates' => $found->pluck('id')->all(),
                'payload' => $understanding->payload,
                'hint' => $understanding->hint,
                'deterministic' => $understanding->deterministic,
                'expires_at' => now()->addMinutes(self::CHOICE_TTL_MINUTES)->toDateTimeString(),
            ], fn ($value) => $value !== null),
        );
    }

    /**
     * Reads a bare "2" against the list we last offered.
     *
     * Anything that is not a plain number in range falls through and is treated
     * as a new command — which also drops the offer, since a person who typed a
     * sentence has moved on from it.
     *
     * @return array{0: Understanding, 1: Customer}|null
     */
    private function chosenFromPendingList(User $seller, string $content): ?array
    {
        $offer = AssistantMessage::lastPendingChoiceFor($seller)
            ?->pendingOffer(AssistantMessage::OFFER_CHOICE);

        if (! $offer || ! preg_match('/^\s*(\d{1,2})\s*$/', $content, $matches)) {
            return null;
        }

        $customerId = $offer['candidates'][((int) $matches[1]) - 1] ?? null;
        $intent = AssistantIntent::tryFrom($offer['intent']);

        if (! $customerId || ! $intent) {
            return null;
        }

        // Re-read inside the tenant rather than trusting the stored id: minutes
        // passed, and the customer may have been deleted or moved since the
        // list was offered.
        $customer = Customer::find($customerId);

        if (! $customer) {
            return null;
        }

        return [
            new Understanding(
                $intent,
                payload: $offer['payload'] ?? null,
                hint: $offer['hint'] ?? null,
                deterministic: (bool) ($offer['deterministic'] ?? false),
            ),
            $customer,
        ];
    }

    /**
     * The policy check the assistant has instead of route model binding.
     *
     * `ResolveCustomer` already searches inside the tenant, so this should never
     * fire — which is exactly why it is here. The customer came from a name
     * typed into a chat and an id stored minutes ago, and "the tenant was
     * surely right" is the assumption this whole codebase treats as unsafe.
     *
     * The ability comes from the intent rather than being named here, so a
     * write can never reach a customer through the check written for a read.
     */
    private function authorized(User $seller, Customer $customer, AssistantIntent $intent): Customer
    {
        abort_unless($seller->can($intent->ability(), $customer), 403);

        return $customer;
    }

    /**
     * A message that arrived with nothing readable in it.
     *
     * Two sentences rather than one, because the two cases are not the same
     * mistake. Somebody whose voice note came back empty did the right thing
     * and hit silence, a bad line or a provider having a bad minute; somebody
     * who sent a sticker is being told what this channel takes.
     */
    private function nothingToRead(AssistantMessage $inbound): string
    {
        return $this->spoken($inbound)
            ? 'Não consegui entender esse áudio. Pode mandar de novo, ou escrever?'
            : 'Por enquanto eu entendo texto e áudio. Me escreve ou manda um áudio 🙂';
    }

    /**
     * Whether this message reached us as a voice note.
     *
     * The media reference and not the transcription status: the reference is
     * there from the webhook onwards and survives every outcome, so it answers
     * the same way for a note that was read perfectly and one nothing could be
     * made out of.
     */
    private function spoken(AssistantMessage $inbound): bool
    {
        return filled($inbound->metadata['media']['id'] ?? null);
    }

    /**
     * Puts what was heard above the answer, when the question was spoken.
     *
     * The same argument the customer timeline already makes by labelling a
     * transcript "transcrição automática": a transcription error read as what
     * somebody actually said is the expensive kind of wrong. Out loud, "br do
     * Marcos" and "br do Marcelo" are one syllable apart, and without this a
     * briefing for the wrong customer arrives looking perfectly correct.
     *
     * It is dropped rather than truncated when there is no room for it.
     * `Reply::fit()` has already put the deep link at the end of the answer,
     * and refitting a longer string would cut that link off — so the echo is
     * what goes, not the thing it is a caption for.
     */
    private function heard(AssistantMessage $inbound, string $text): string
    {
        if (! $this->spoken($inbound) || blank($inbound->content)) {
            return $text;
        }

        $echo = '_🎤 "'.Str::limit(Str::squish($inbound->content), self::ECHO_LENGTH).'"_'."\n\n";

        return Str::length($echo.$text) <= Reply::MAX_LENGTH ? $echo.$text : $text;
    }

    private function welcome(User $seller, CommandRegistry $registry): string
    {
        $firstName = explode(' ', $seller->name)[0];

        return "WhatsApp conectado, {$firstName}! ".
            'A partir de agora eu te aviso quando um cliente esfriar'
            .($seller->receivesDeliveryNotices() ? ' ou uma mensagem sua não for entregue' : '').".\n\n".
            $registry->for(AssistantIntent::Help)->handle($seller, null);
    }

    private function send(SendAssistantReply $replier, AssistantMessage $inbound, Answer $reply): void
    {
        $replier->handle(
            $inbound->user,
            $this->heard($inbound, $reply->text),
            $reply->intent,
            $reply->pending,
            $reply->customer,
            $reply->wrote,
        );

        $inbound->update([
            'status' => 'done',
            'intent' => $reply->intent?->value ?? $inbound->intent,
        ]);
    }
}
