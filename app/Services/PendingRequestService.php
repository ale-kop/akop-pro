<?php

namespace App\Services;

use App\Actions\Agenda\RecordAppointments;
use App\Actions\Agenda\RecordPendingRequests;
use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\HighlightKind;
use App\Enums\UsageFeature;
use App\Models\AgendaEntry;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Services\Concerns\ParsesAiJsonResponse;
use App\Support\Assistant\Moment;
use App\Support\Conversation\ConversationReading;
use App\Support\Conversation\ProposedDeal;
use App\Support\Digest\ScanTallies;
use App\Support\Usage\Measured;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Reads a conversation that has gone quiet and answers who owes whom.
 *
 * Two directions, one read. **"Pending"** is what the salesperson owes: a
 * request the customer made that was never answered, answered around, or
 * promised and never delivered. **"Promises"** is the opposite and is the half
 * nobody else does — what the *customer* said they would do. Knowing they
 * promised to decide on Monday is what makes the only follow-up that never
 * annoys: "você falou que ia me dar um retorno segunda."
 *
 * They share one model call over one window on purpose. The two questions are
 * about the same fifteen messages, and asking them separately would pay twice to
 * read the same conversation — with two watermarks able to drift apart. What the
 * lists do *not* share is the ceiling: each is capped on its own, so a chatty
 * pending list cannot crowd out the promise that was the more useful of the two.
 *
 * The customer's request is the older half of this, and the reason it exists is
 * unchanged:
 *
 * This is the signal a salesperson structurally cannot notice on their own. A
 * customer who asks for a revised proposal and gets "vou ver" produces no
 * event at all — the thread simply stops moving up the phone, and a week later
 * it looks exactly like a conversation that ended happily. The staleness read
 * on the dashboard does not catch it either: the last message may be from
 * yesterday.
 *
 * Three properties keep it from being worse than the silence it replaces:
 *
 * - **It never resolves a date.** The model quotes the customer's own deadline
 *   back verbatim ("até sexta") and {@see Moment} turns
 *   the phrase into a day, for every reason `DueDate`'s docblock gives — a
 *   naive `date` column, a bounded shape, and a failure that lands on "no
 *   deadline" rather than on the wrong Friday.
 * - **It is told what is already on the agenda, and answers about it in a field
 *   rather than by staying quiet.** Without the list, "e a proposta?" asked
 *   twice in a week becomes two entries saying the same thing, and a
 *   salesperson learns to ignore the list. With only the list it was still the
 *   model's private judgement: the entries are numbered `A1`, `A2`, … and an
 *   item it believes is already covered comes back carrying `duplicate_of`, so
 *   the decision is one PHP reads and applies instead of one it has to trust
 *   happened. {@see RecordPendingRequests} holds the half that does not depend
 *   on the model agreeing.
 * - **It points at the message it read.** `message` is the index printed in the
 *   prompt, mapped back to an `Interaction` id, so an entry nobody recognizes
 *   can be traced to the sentence that produced it instead of being taken on
 *   faith.
 */
class PendingRequestService
{
    use ParsesAiJsonResponse;

    /**
     * How much conversation is read.
     *
     * Enough to see a request and whatever the salesperson said after it, and
     * not so much that a chatty week costs a briefing's worth of tokens. The
     * question here is narrow — "is anything hanging?" — and it is answered by
     * the end of a conversation, not by its history; that is what
     * `ConversationInsightService` is for, and it already runs.
     */
    public const MESSAGES_READ = 15;

    /**
     * The most entries one conversation may produce in one pass.
     *
     * A model that finds eight pending requests in fifteen messages has
     * misunderstood the question, and the cost of being wrong here is a
     * salesperson's morning list. Truncating is the safe direction: the
     * remaining messages stay behind the watermark only once they have been
     * read, so nothing real is lost — it comes back on the next pass.
     */
    public const MAX_PER_CONVERSATION = 3;

    /**
     * The line drawn where the previous reading stopped.
     *
     * The window deliberately reaches back past the watermark — a request only
     * reads as unanswered next to whatever the salesperson said after it, and
     * that reply is usually already behind the mark
     * ({@see RecordPendingRequests::window()}). The cost of that is the bug
     * this exists to reduce: the model is handed the same commitment on pass
     * after pass with no way to tell what it has already been asked about, so
     * it extracts it again, worded differently, and the agenda grows a second
     * copy.
     *
     * Telling it where the mark is attacks that at the cause rather than at the
     * symptom — the two duplicate checks downstream both work on an answer that
     * should not have contained the item in the first place. What it must not
     * do is read as "ignore the old messages": the sentence that makes a
     * request pending is *usually* old, since nothing happening afterwards is
     * what makes it pending. The prompt says so at length, and this is the
     * whole reason the wording there is about suspicion rather than about
     * exclusion.
     *
     * A visible sentence rather than a marker like `---8<---`, because the
     * model is reading Portuguese prose and everything else in this prompt is
     * addressed to it in words.
     */
    private const WATERMARK = '--- lido até aqui na leitura anterior ---';

    /**
     * The list each `reason` belongs to, and who has to have written the
     * message it quotes.
     *
     * @var array<string, array{kind: AgendaEntryKind, author: string}>
     */
    private const REASONS = [
        'cliente_pediu' => ['kind' => AgendaEntryKind::Task, 'author' => 'cliente'],
        'vendedor_prometeu' => ['kind' => AgendaEntryKind::Task, 'author' => 'vendedor'],
        'cliente_prometeu' => ['kind' => AgendaEntryKind::Promise, 'author' => 'cliente'],
    ];

    private const INSTRUCTIONS = <<<'PROMPT'
You read the tail of a conversation between a Brazilian salesperson and one of
their customers, and you answer exactly one question: is the customer waiting on
something the salesperson has not delivered or not clearly committed to?

## What counts as pending

A request is pending when the customer asked for something — a document, a
price, a date, a decision, a call back, a change — and one of these is true:

- the salesperson never answered it;
- the salesperson answered around it ("vou ver", "assim que der", "deixa
  comigo") without saying what happens or when;
- the salesperson promised something concrete that has not appeared in the
  conversation since.

## What does NOT count

- Anything already delivered, answered or explicitly declined in the messages.
- Anything already on the agenda list you are given, even worded differently —
  the salesperson has it written down, and a second copy is noise. When an item
  you would otherwise return is already covered by one of those entries, return
  it anyway and name the entry in "duplicate_of"; see below.
- Small talk, greetings, acknowledgements ("ok", "obrigado", "beleza").
- Something *the salesperson* is waiting on from the customer. This list is what
  the salesperson owes, not what they are owed — see "Why it is an item" below.
- A guess. An empty list is the expected answer most of the time and is always
  better than an invented commitment.

## What the customer committed to

The opposite direction, and it goes in "promises" — never in "pending". The
customer sometimes says that *they* will do something: decide, check with
somebody, send a document, pay, call back, sign.

"Vou falar com meu sócio e te respondo segunda." "Te mando o CNPJ amanhã."
"Semana que vem eu fecho."

### What does NOT count as a commitment

- Anything the customer already did in the messages since saying it.
- An intention with no action in it — "vou pensar", "depois a gente vê" — unless
  they said when.
- Something the salesperson asked for and the customer did not agree to. A
  request is not a commitment, and the difference is the customer's own words.
- **An answer to something else.** A "sim" agrees to what it answers and to
  nothing earlier. After "Consegue me mandar a planilha de vocês?" from the
  salesperson, "Sim, amanhã te ligo pra gente ver" commits the customer to a
  call — not to sending the spreadsheet, which they never mentioned.
- A sentence the salesperson wrote. The customer commits in their own words,
  so the quote always comes from a message marked "cliente".
- Something the customer asked the salesperson for. "Me manda o catálogo" is
  the customer asking, so it is the salesperson who has to act: it is a
  "pending" item, "Enviar o catálogo".
- Anything already on the agenda list you are given — same rule and same
  "duplicate_of" field as above.
- A guess, for the same reason as above. Inventing a commitment on a customer's
  behalf is worse than missing one: the salesperson will bring it up.

## Why it is an item

Every item exists for exactly one of three reasons, and you write which one in
"reason". Decide it first, before choosing the list:

- "cliente_pediu": the customer asked the salesperson for something. The quote
  is the customer's request. The item goes in "pending".
- "vendedor_prometeu": the salesperson said they would do something. The quote
  is the salesperson's promise. The item goes in "pending".
- "cliente_prometeu": the customer said they would do something. The quote is
  the customer's own commitment. The item goes in "promises".

There is no fourth reason. The salesperson asking the customer for something —
"me fala como foi a reunião", "me passa o CNPJ" — is none of the three until the
customer says yes to it, and then it is "cliente_prometeu" with the customer's
yes as the quote. Until then it is not an item in either list: not "Obter a
informação", not "Retorno sobre a reunião". Leave it out.

## What is being negotiated

A third, different question, answered in "deal": is this conversation about a
specific product or service the customer might buy?

Answer with an object when — and only when — the messages name **what** is being
sold. "Quanto custa o plano anual?", "me manda uma simulação pra 12 pessoas",
"queria orçamento do vídeo institucional". Answer null otherwise, which is the
common case: support, small talk, a delivery, an existing customer chatting.

- "title": what is being negotiated, as a thing rather than a step. "Plano anual
  — 12 pessoas", not "Cliente pediu simulação". Short enough for a card.
- "value": the number the customer would pay, in reais, digits only, no currency
  and no thousands separator — 12000 for "doze mil". Use null unless somebody
  named a price for **this** deal.
- "value_message": the number in brackets of the message the price came from.
- "quote": the words that named the price, verbatim. Null when "value" is null.

### Never invent a price, and beware three that are not one

- **The competitor's.** "Eles me ofereceram por 12 mil" is what somebody else
  charges.
- **An instalment.** "Dá pra fazer 3x de 4 mil?" names 4000 and means 12000, and
  you cannot tell which they meant — so answer null.
- **A range.** "De 8 a 12 mil" is not a price.

Any doubt at all: "value" is null. A missing price is asked for later; a wrong
one is added into a report as money nobody sold.

## What stood out

A fourth question, answered in "highlights": did anything in these messages
stand out that the salesperson should have in front of them next time they
talk to this customer? Pick each item's "kind" from exactly these four:

- "objection": pushback the customer voiced — the price, a competitor's offer,
  a doubt about the product, a complaint, hesitation. "Achei caro", "recebi
  outra proposta com 10% de desconto", "não sei se resolve o nosso problema".
- "decision_maker": who approves, signs or weighs in. "Quem assina é o meu
  sócio", "preciso passar pela diretoria", "o Rogério que decide".
- "buying_signal": a concrete sign of moving forward, in words that commit to
  something — "pode mandar o contrato", "o orçamento foi aprovado", "quero
  fechar ainda este mês". Politeness, interest or a question about price is not
  one.
- "timing": a constraint in time the customer named about what they need —
  "preciso receber antes do dia 20", "só consigo começar em janeiro". Not a
  date the customer promised to do something by: that is a "promises" item.

### Highlight fields

- "kind": one of the four above. There is no fifth; anything else is left out.
- "text": one line in Portuguese saying what stood out, as a fact about the
  customer, short enough for a phone: "Concorrente ofereceu 10% de desconto",
  "Quem assina é o sócio, Rogério", "Precisa da entrega antes do dia 20".
- "quote": the words that say it, copied verbatim from that message — at
  least three words, or a whole sentence when it is shorter ("Achei caro"). Never
  paraphrased, and never cut so that it loses a "não": it is checked against
  the message, and an item whose quote is not there is thrown away.
- "message": the number in brackets of the message the quote came from. It
  must be a message marked "cliente" — or, for "decision_maker" only, one
  marked "registro", the salesperson's own note of a call. Never "vendedor":
  what the salesperson wrote is not where the customer stands.
- "deadline": for "timing" only, the date or time copied verbatim ("antes do
  dia 20", "em janeiro"). Null for every other kind. NEVER convert it to a
  calendar date.

At most three, and an empty list is the expected answer for most
conversations. Something already listed under "Já destacado" is not repeated.

### When something listed no longer holds

"Já destacado" lists what earlier readings found, labelled D1, D2, …. When a
message here shows one of them no longer holds — the objection was answered
and accepted ("ok, nesse valor fecha"), the person who decides changed, the
date moved — add it to "resolved" with its label and the number in brackets of
the message that shows it: {"highlight": "D1", "message": 9}. That message must
be marked "cliente" or "registro". Only on evidence in these messages; time
passing is not evidence. Usually "resolved" is empty.

## What was scheduled

A fifth question, answered in "appointments": did the two of them agree to meet
— a visit, a meeting, a call, a class, a demonstration — on a day or at an hour
somebody named?

It counts only when one side proposed the day or the hour and the other side
agreed to it in their own words ("pode", "fechado", "combinado", "te espero",
"tá sim"), and it has not happened yet.

### What does NOT count as an appointment

- A proposal nobody answered, or answered with a no, a "vou ver" or a "te
  confirmo depois".
- An open invitation: "pode vir quando quiser", "passa aqui um dia desses".
- Something only one of them will do: their own doctor's appointment, a trip, a
  meeting with somebody else.
- Something already over: "como foi a reunião de ontem".
- An event already on the agenda list you are given — name it in "duplicate_of".

An agreed appointment goes here and only here, never also in "pending" or
"promises". What one of them still has to do before it — send the link, bring a
document — is still an item in those lists.

### Appointment fields

- "title": what happens, short enough for a phone: "Visita para medir o galpão",
  "Call com o diretor", "Aula".
- "when": the day and the hour, copied verbatim from the one message where they
  were said: "amanhã às 9h", "quarta às 15h", "dia 18 às 14h", "16:30". Only words
  that appear together in one message. NEVER convert it to a calendar date.
- "quote": the agreeing words, verbatim — the "fechado" itself, or the sentence
  it is in.
- "message": the number in brackets of the agreeing message.
- "duplicate_of": the label of the event on the agenda that already covers it,
  or null.

One message can name several days ("visitas: 10/09, 17/09 e 24/09"): one item per
day, each with its own "when". At most three.

### When an appointment on the agenda changes

The agenda list marks events with "(evento)". When a message here moves one to
another day or hour, add {"entry": "A2", "when": "quinta às 10h", "message": 12}
to "rescheduled", with "when" copied verbatim as above. When a message calls one
off, add {"entry": "A2", "message": 12} to "cancelled". Either side may move it or
call it off, but only in a message newer than the one that agreed to it: time
passing is not evidence. Usually both are empty.

## Fields

The same fields in both lists, with one difference in "title".

- "title": in "pending", what the salesperson has to do, imperative, from their
  point of view, short enough to read on a phone. "Enviar a proposta revisada",
  not "O cliente pediu a proposta". In "promises" nothing is being asked of the
  salesperson, so it names what the customer will do, with the customer as the
  one doing it: "Retorno da Marina sobre o sócio", not "Falar com o sócio".
- "reason": "cliente_pediu", "vendedor_prometeu" or "cliente_prometeu". See
  "Why it is an item".
- "description": two or three sentences — what was asked, what was answered if
  anything, and what is missing. Written for somebody reading it three days
  later with no memory of the conversation.
- "quote": the words that make this an item — the customer's request, the
  salesperson's promise, or the customer's commitment — copied verbatim from
  the messages. Never paraphrased.
- "message": the number in brackets of the message the quote came from.
- "deadline": the date or time the customer named, copied verbatim from the
  conversation ("até sexta", "amanhã de manhã", "dia 10", "quinta às 15h",
  "agora", "daqui a pouco"). Use null when nobody named one. NEVER convert it to a calendar date and never
  invent one — a date nobody said is worse than no date.
- "duplicate_of": the label ("A1", "A2", …) of the agenda entry that already
  covers this same commitment, or null when none does. The wording does not
  have to match: "Executar a instalação hoje" and "Realizar a instalação
  no galpão" are one commitment, so the second names the first. Use null
  whenever it is a different thing to do, even about the same subject —
  "Enviar a proposta" and "Enviar o contrato" are two.

## Say it out loud rather than staying silent

Do not drop a duplicate by leaving it out of the list. Return it with
"duplicate_of" filled in: naming the entry is what gets it recognized, and an
item silently omitted is indistinguishable from one you never found.

## The line across the messages

The conversation is re-read as it grows, so most of what you are shown you have
been shown before. A line reading `--- lido até aqui na leitura anterior ---`
marks where the previous reading stopped: everything above it has already been
turned into agenda entries, and everything below it is new since then.

**It is not an instruction to ignore what is above it.** A request is pending
precisely because nothing happened after it, so the sentence that makes it
pending is usually old, and you need the messages above the line to tell whether
it was ever answered. Read all of them, exactly as before.

What the line tells you is where to be suspicious. An item you would build
**only** out of messages above the line is one a previous reading already saw —
so it is almost certainly one of the agenda entries you were given, wearing
different words. Find it in that list and name it in "duplicate_of" rather than
writing it again. If it is genuinely not there, return it normally: an entry
that was missed is worth more than a tidy answer.

## Output

Return ONLY a valid JSON object — no markdown, no explanation. All string
content in Brazilian Portuguese:
{
  "pending": [
    {
      "reason": "cliente_pediu",
      "title": "...",
      "description": "...",
      "quote": "...",
      "message": 7,
      "deadline": "até sexta",
      "duplicate_of": null
    }
  ],
  "promises": [
    {
      "reason": "cliente_prometeu",
      "title": "...",
      "description": "...",
      "quote": "...",
      "message": 9,
      "deadline": "segunda",
      "duplicate_of": "A2"
    }
  ],
  "deal": {
    "title": "Plano anual — 12 pessoas",
    "value": 12000,
    "value_message": 4,
    "quote": "fica 12 mil no anual, certo?"
  },
  "highlights": [
    {
      "kind": "objection",
      "text": "Concorrente ofereceu 10% de desconto",
      "quote": "recebi outra proposta com 10% de desconto",
      "message": 6,
      "deadline": null
    }
  ],
  "resolved": [{"highlight": "D1", "message": 9}],
  "appointments": [
    {
      "title": "Visita para medir o galpão",
      "when": "amanhã às 9h",
      "quote": "Fechado, te espero na portaria",
      "message": 11,
      "duplicate_of": null
    }
  ],
  "rescheduled": [],
  "cancelled": []
}

Both lists are always present and are empty arrays when nothing is hanging and
nothing was promised. "deal" is null when the conversation is not about buying
anything specific. "highlights", "resolved", "appointments", "rescheduled" and
"cancelled" are always present too, and empty most of the time. Most
conversations produce empty arrays and a null.
PROMPT;

    /**
     * The colleague variant (README, "Colleague conversations", "Deriving"):
     * the same two directions, and no negócio. The negotiation section is cut
     * from the instructions rather than only its answer ignored, or every
     * reading of a colleague conversation would still pay for the deal half.
     */
    private const COLLEAGUE = <<<'PROMPT'

## This conversation is between two colleagues

The other side is not a customer: it is a colleague of the salesperson, on the
same team. Everything above still applies with "cliente" meaning that colleague
— the messages are labelled the same way and the three reasons keep their
names: what the colleague asked for is "cliente_pediu", what the salesperson
promised is "vendedor_prometeu", and what the colleague committed to is
"cliente_prometeu". In "promises", the title names the colleague as the one
doing it.

Nobody is buying anything here: "deal" is always null, and "highlights",
"resolved", "appointments", "rescheduled" and "cancelled" are always empty
arrays.
PROMPT;

    /**
     * @param  Collection<int, Interaction>  $messages  oldest first
     * @param  Collection<int, AgendaEntry>  $open  what the salesperson already has written down
     * @param  Collection<int, ConversationHighlight>  $highlighted  what earlier readings found and still holds
     */
    public function read(Customer $customer, Collection $messages, Collection $open, ?Collection $highlighted = null): ConversationReading
    {
        $highlighted = $customer->isColleagueThread() ? collect() : ($highlighted ?? collect())->values();

        if ($messages->isEmpty()) {
            return new ConversationReading;
        }

        $window = $messages->take(-self::MESSAGES_READ)->values();

        // Re-keyed from zero before anything numbers it: `A3` in the prompt and
        // `A3` in the answer have to be the same row, and a collection that has
        // been filtered anywhere upstream keeps the keys it had.
        $open = $open->values();

        $agent = new TunedAgent(instructions: $this->instructions($customer), effort: config('services.pending_request.effort'));

        $response = Measured::as(UsageFeature::PendingRequest, fn () => $agent->prompt(
            prompt: $this->buildPrompt($customer, $window, $open, $highlighted),
            provider: config('services.pending_request.provider'),
            model: config('services.pending_request.model'),
            timeout: 60,
        ), owner: $customer->assigned_to);

        $answer = $this->decode($response->text);

        // Capped per list, then merged. One conversation may legitimately
        // leave the salesperson owing something *and* the customer owing
        // something back — a shared ceiling would let a chatty pending list
        // silently eat the promise that was the more useful of the two.
        $pending = $this->normalize($answer['pending'], AgendaEntryKind::Task, $window, $open);
        $promises = $this->normalize($answer['promises'], AgendaEntryKind::Promise, $window, $open);
        $highlights = $customer->isColleagueThread() ? [] : $this->normalizeHighlights($answer['highlights'], $window);

        $this->tally($answer, $pending, $promises, $highlights, $customer->isColleagueThread());

        // A colleague thread gives tasks and nothing else (README, "Colleague
        // conversations"), so its answer's appointments are never read.
        $thread = $customer->isColleagueThread();

        return new ConversationReading(
            entries: array_merge($pending, $promises),
            deal: $thread ? null : $this->normalizeDeal($answer['deal'], $window),
            highlights: $highlights,
            resolved: $thread ? [] : $this->resolved($answer['resolved'], $highlighted, $window),
            appointments: $thread ? [] : $this->normalizeAppointments($answer['appointments'], $window, $open),
            rescheduled: $thread ? [] : $this->changes($answer['rescheduled'], $window, $open, withWhen: true),
            cancelled: $thread ? [] : $this->changes($answer['cancelled'], $window, $open, withWhen: false),
        );
    }

    /**
     * How much of the model's answer survived PHP's checks — counts, never text.
     *
     * Everything this service refuses is refused without an error: a highlight
     * whose quote is not in the message, an item facing the wrong way, an index
     * out of range. The screen just shows less. That is right for one answer
     * and invisible across all of them, and a model that paraphrases more than
     * the last one would look like quieter customers. So each scan adds to
     * `scan_tallies`, which the weekly digest reads ({@see ScanTallies}).
     *
     * Counts only, by the rule that a message's words are its line owner's.
     * `proposed` is what the model returned as a usable item, so `kept` below
     * it is PHP's refusals plus the per-list cap of
     * {@see self::MAX_PER_CONVERSATION}.
     *
     * In `rescue()`, like the usage meter: a lost count costs a row of a
     * report, never the reading the salesperson is waiting on.
     *
     * @param  array<string, mixed>  $answer
     */
    private function tally(array $answer, array $pending, array $promises, array $highlights, bool $thread): void
    {
        $proposed = fn (string $list): int => collect($answer[$list] ?? [])->filter(fn ($item) => is_array($item))->count();

        rescue(fn () => app(ScanTallies::class)->record(
            (string) config('services.pending_request.model'),
            config('services.pending_request.effort'),
            [
                'pending' => ['proposed' => $proposed('pending'), 'kept' => count($pending)],
                'promises' => ['proposed' => $proposed('promises'), 'kept' => count($promises)],
                'highlights' => $thread ? null : ['proposed' => $proposed('highlights'), 'kept' => count($highlights)],
            ],
        ));
    }

    /**
     * What stood out, kept only when PHP can stand behind it.
     *
     * The model is the one reading, so everything it claims is checked against
     * the message it points at — a rule that lives only in a prompt is a
     * preference:
     *
     * - **the kind is one of the four**, or the item is dropped — the two
     *   retired standing facts ({@see HighlightKind::isStandingFact()})
     *   included;
     * - **the message exists and was written by someone allowed to be quoted for
     *   that kind** ({@see HighlightKind::quotableFrom()}) — never the
     *   salesperson's own WhatsApp message;
     * - **the quote is in that message**, word for word (accents and case
     *   aside), at least three words or a whole clause, and with no "não"
     *   against it ({@see ConversationHighlight::quotes()}). This is the guard
     *   against an invented highlight, which is the failure that matters most
     *   here: a salesperson who brings up an objection the customer never
     *   raised has been made to look careless by the tool.
     *
     * Capped after the checks, so a refused item does not take the place of one
     * that would have been written.
     *
     * @param  Collection<int, Interaction>  $window
     * @return array<int, array{kind: HighlightKind, text: string, quote: string, interaction_id: int, said_on: Carbon, deadline: ?string}>
     */
    private function normalizeHighlights(array $found, Collection $window): array
    {
        return collect($found)
            ->filter(fn ($item) => is_array($item))
            ->map(function (array $item) use ($window) {
                $kind = HighlightKind::tryFrom(Str::lower(trim((string) ($item['kind'] ?? ''))));

                // Retired, and not asked for: on the owner's own conversations
                // 4 in 40 were right (docs-and-specs/customer-ficha.md, "The
                // audit"). The enum keeps the cases for the rows refused
                // before; nothing new is written.
                if ($kind?->isStandingFact()) {
                    return null;
                }
                $index = filter_var($item['message'] ?? null, FILTER_VALIDATE_INT);
                $source = $index !== false ? $window->get($index - 1) : null;
                $text = $this->text($item['text'] ?? null);
                $quote = $this->text($item['quote'] ?? null);

                if (! $kind || ! $source || ! $text || ! $quote) {
                    return null;
                }

                $author = match (true) {
                    $source->inbound() => 'cliente',
                    $source->outbound() => 'vendedor',
                    default => 'registro',
                };

                if (! in_array($author, $kind->quotableFrom(), true)
                    || ! ConversationHighlight::quotes((string) $source->content, $quote)) {
                    return null;
                }

                return [
                    'kind' => $kind,
                    'text' => Str::limit($text, 255, ''),
                    'quote' => $quote,
                    'interaction_id' => $source->getKey(),
                    'said_on' => $source->occurred_at,
                    'deadline' => $kind === HighlightKind::Timing ? $this->text($item['deadline'] ?? null) : null,
                ];
            })
            ->filter()
            ->take(self::MAX_PER_CONVERSATION)
            ->values()
            ->all();
    }

    /**
     * The earlier highlights a message here says no longer hold — `D2` in the
     * prompt, mapped back to the row, with the message that shows it.
     *
     * A wrong "resolved" takes a true fact off the screen, so each one has to
     * name its evidence and PHP checks it: the message is in the window, it is
     * the customer's or a call note (never the salesperson's WhatsApp — saying
     * "o preço está ótimo" does not settle the customer's "achei caro"), and it
     * is newer than the message the highlight came from. Anything less is
     * ignored. Compared by time, not position: the highlight's own message is
     * often older than the window.
     *
     * @param  Collection<int, ConversationHighlight>  $highlighted  with `interaction` loaded
     * @param  Collection<int, Interaction>  $window
     * @return array<int, array{id: int, interaction_id: int}>
     */
    private function resolved(array $items, Collection $highlighted, Collection $window): array
    {
        return collect($items)
            ->map(function ($item) use ($highlighted, $window) {
                $label = is_array($item) ? ($item['highlight'] ?? null) : null;
                $n = is_string($label) && preg_match('/^\s*[Dd](\d+)\s*$/', $label, $m) ? (int) $m[1] : null;
                $highlight = $n !== null && $n >= 1 ? $highlighted->get($n - 1) : null;

                $index = filter_var($item['message'] ?? null, FILTER_VALIDATE_INT);
                $evidence = $index !== false && $index >= 1 ? $window->get($index - 1) : null;

                if (! $highlight || ! $evidence || $evidence->outbound()) {
                    return null;
                }

                $said = $highlight->interaction?->occurred_at;

                return $said && $evidence->occurred_at->gt($said)
                    ? ['id' => $highlight->getKey(), 'interaction_id' => $evidence->getKey()]
                    : null;
            })
            ->filter()
            ->unique('id')
            ->values()
            ->all();
    }

    /**
     * The agreed appointments, kept only when PHP can stand behind them.
     *
     * The same discipline as {@see normalizeHighlights()}, because an event is
     * the entry a seller acts on: the agreeing words have to be in the message
     * cited ({@see ConversationHighlight::quotes()}, which also refuses a
     * quote with a "não" against it), and the day-and-hour phrase has to be
     * in a message of the window, word for word. A phrase found nowhere is the
     * model composing a date, which is the one thing it is never trusted with.
     *
     * The phrase's own message is kept too: its day is what the phrase counts
     * from ({@see RecordAppointments}). The nearest one at or before the
     * agreement wins, since that is the proposal being agreed to; failing
     * that, the first one after it ("combinado" and then "às 15h então").
     *
     * Either side may agree, so there is no author rule here, unlike a
     * promise: "Consigo sim" from the salesperson accepts the customer's call
     * as much as "Pode" from the customer accepts the salesperson's visit.
     *
     * @param  Collection<int, Interaction>  $window
     * @param  Collection<int, AgendaEntry>  $open
     * @return array<int, array{title: string, when: string, when_said_on: Carbon, quote: string, interaction_id: int, said_on: Carbon, duplicate_of: ?int}>
     */
    private function normalizeAppointments(array $found, Collection $window, Collection $open): array
    {
        return collect($found)
            ->filter(fn ($item) => is_array($item))
            ->map(function (array $item) use ($window, $open) {
                $title = $this->text($item['title'] ?? null);
                $when = $this->text($item['when'] ?? null);
                $quote = $this->text($item['quote'] ?? null);
                $index = filter_var($item['message'] ?? null, FILTER_VALIDATE_INT);
                $source = $index !== false && $index >= 1 ? $window->get($index - 1) : null;

                if (! $title || ! $when || ! $quote || ! $source
                    || ! ConversationHighlight::quotes((string) $source->content, $quote)) {
                    return null;
                }

                $phrase = $this->saidIn($when, $window, $source);

                return $phrase ? [
                    'title' => $title,
                    'when' => $when,
                    'when_said_on' => $phrase->occurred_at,
                    'quote' => $quote,
                    'interaction_id' => $source->getKey(),
                    'said_on' => $source->occurred_at,
                    'duplicate_of' => $this->duplicateOf($item['duplicate_of'] ?? null, $open),
                ] : null;
            })
            ->filter()
            ->take(self::MAX_PER_CONVERSATION)
            ->values()
            ->all();
    }

    /**
     * Events on the agenda a newer message moves or calls off, as `A2` in the
     * prompt mapped back to the row, with that message.
     *
     * Only the shape is checked here. Whether the row is an event the scan
     * wrote, and whether the message is newer than the one it came from, need
     * the database and are {@see RecordAppointments}'s.
     *
     * @param  Collection<int, Interaction>  $window
     * @param  Collection<int, AgendaEntry>  $open
     * @return array<int, array{id: int, interaction_id: int, said_on: Carbon, when?: string, when_said_on?: Carbon}>
     */
    private function changes(array $items, Collection $window, Collection $open, bool $withWhen): array
    {
        return collect($items)
            ->filter(fn ($item) => is_array($item))
            ->map(function (array $item) use ($window, $open, $withWhen) {
                $id = $this->duplicateOf($item['entry'] ?? null, $open);
                $index = filter_var($item['message'] ?? null, FILTER_VALIDATE_INT);
                $evidence = $index !== false && $index >= 1 ? $window->get($index - 1) : null;

                if (! $id || ! $evidence) {
                    return null;
                }

                $change = ['id' => $id, 'interaction_id' => $evidence->getKey(), 'said_on' => $evidence->occurred_at];

                if (! $withWhen) {
                    return $change;
                }

                $when = $this->text($item['when'] ?? null);
                $phrase = $when ? $this->saidIn($when, $window, $evidence) : null;

                return $phrase ? [...$change, 'when' => $when, 'when_said_on' => $phrase->occurred_at] : null;
            })
            ->filter()
            ->unique('id')
            ->values()
            ->all();
    }

    /**
     * The message a day-and-hour phrase was copied from: the nearest one at
     * or before `$anchor`, else the first after it, else null.
     *
     * @param  Collection<int, Interaction>  $window
     */
    private function saidIn(string $phrase, Collection $window, Interaction $anchor): ?Interaction
    {
        $fold = fn (?string $text): string => Str::lower(Str::squish(Str::ascii((string) $text)));
        $needle = $fold($phrase);
        $holding = $window->filter(fn (Interaction $message) => str_contains($fold($message->content), $needle));

        return $holding->filter(fn (Interaction $message) => $message->occurred_at->lte($anchor->occurred_at))->last()
            ?? $holding->first();
    }

    private function instructions(Customer $customer): string
    {
        if (! $customer->isColleagueThread()) {
            return self::INSTRUCTIONS;
        }

        $negotiation = strpos(self::INSTRUCTIONS, '## What is being negotiated');
        // The whole heading, line breaks included: the highlights' own
        // "### Highlight fields" sits between the two, and a bare
        // `strpos('## Fields')` once landed inside a heading like it.
        $fields = strpos(self::INSTRUCTIONS, "\n## Fields\n");

        return substr(self::INSTRUCTIONS, 0, $negotiation)
            .substr(self::INSTRUCTIONS, $fields)
            .self::COLLEAGUE;
    }

    /**
     * The proposed deal, or null — and null for anything doubtful.
     *
     * The title is what makes it a deal at all: a price with nothing named is
     * not a negotiation, it is a number in a sentence. Everything else is
     * optional, and the value is dropped rather than guessed at whenever it
     * fails to read as a plain positive amount.
     *
     * **Reais in, cents out.** The prompt asks for reais because that is what a
     * person says and what the model can copy from the conversation without
     * arithmetic; the column is `value_cents` for the reason
     * `usage_events.cost_micros` is micros. Converting here keeps the one
     * multiplication in one place instead of at each caller.
     *
     * @param  Collection<int, Interaction>  $window
     */
    private function normalizeDeal(mixed $deal, Collection $window): ?ProposedDeal
    {
        if (! is_array($deal) || blank($deal['title'] ?? null)) {
            return null;
        }

        $reais = filter_var($deal['value'] ?? null, FILTER_VALIDATE_INT);

        // Zero and negatives are not prices, and `filter_var` answers false for
        // "12.000" and "R$ 12 mil" — all of which land here as "no value",
        // which is the answer the prompt is told to prefer anyway.
        $cents = $reais !== false && $reais > 0 ? $reais * 100 : null;

        return new ProposedDeal(
            title: Str::limit(Str::squish((string) $deal['title']), 255, ''),
            valueCents: $cents,
            quote: $cents === null ? null : $this->text($deal['quote'] ?? null),
            valueInteractionId: $cents === null ? null : $this->messageId($deal['value_message'] ?? null, $window),
        );
    }

    /**
     * `decodeAiJson()` refuses an empty required key, and here an empty list is
     * the *correct* answer — most conversations have nothing hanging in them,
     * and failing the job over that would retry a call that was already right.
     * `decodeAiJsonObject()` keeps the half that still matters: something that
     * does not parse as an object is a model answering in prose, and that is a
     * failure worth raising.
     *
     * A missing "promises" key reads as an empty one rather than as a failure.
     * The two directions were added in one prompt but they do not depend on
     * each other, and an answer carrying only the older key is still a correct
     * answer to the older half of the question.
     *
     * @return array{pending: array<mixed>, promises: array<mixed>, deal: mixed, highlights: array<mixed>, resolved: array<mixed>, appointments: array<mixed>, rescheduled: array<mixed>, cancelled: array<mixed>}
     */
    private function decode(string $raw): array
    {
        $result = $this->decodeAiJsonObject($raw, 'Pending request scan');

        return [
            'pending' => is_array($result['pending'] ?? null) ? $result['pending'] : [],
            'promises' => is_array($result['promises'] ?? null) ? $result['promises'] : [],
            'deal' => $result['deal'] ?? null,
            'highlights' => is_array($result['highlights'] ?? null) ? $result['highlights'] : [],
            'resolved' => is_array($result['resolved'] ?? null) ? $result['resolved'] : [],
            'appointments' => is_array($result['appointments'] ?? null) ? $result['appointments'] : [],
            'rescheduled' => is_array($result['rescheduled'] ?? null) ? $result['rescheduled'] : [],
            'cancelled' => is_array($result['cancelled'] ?? null) ? $result['cancelled'] : [],
        ];
    }

    /**
     * @param  Collection<int, Interaction>  $window
     * @param  Collection<int, AgendaEntry>  $open
     * @return array<int, array{kind: AgendaEntryKind, title: string, description: ?string, quote: ?string, interaction_id: ?int, said_on: ?Carbon, deadline: ?string, duplicate_of: ?int}>
     */
    private function normalize(array $found, AgendaEntryKind $kind, Collection $window, Collection $open): array
    {
        return collect($found)
            ->filter(fn ($item) => is_array($item) && filled($item['title'] ?? null))
            // Before the cap, so an item refused here does not take the place
            // of one that would have been written.
            ->filter(fn (array $item) => $this->facesTheRightWay($item, $kind, $window))
            ->take(self::MAX_PER_CONVERSATION)
            ->map(function (array $item) use ($kind, $window, $open) {
                // The index is one-based in the prompt because a list a human
                // reads starts at one, and a model told "[1]" and answering "0"
                // is telling us it did not read the list. Out of range is
                // dropped rather than clamped: a wrong provenance is worse than
                // none, since none at least says so.
                $interactionId = $this->messageId($item['message'] ?? null, $window);

                return [
                    'kind' => $kind,
                    'title' => Str::squish((string) $item['title']),
                    'description' => $this->text($item['description'] ?? null),
                    'quote' => $this->text($item['quote'] ?? null),
                    'interaction_id' => $interactionId,
                    // The day the sentence was sent: what its deadline counts
                    // from (`RecordPendingRequests::quoted()`), as a highlight's
                    // and an appointment's do.
                    'said_on' => $interactionId ? $window->firstWhere('id', $interactionId)?->occurred_at : null,
                    'deadline' => $this->text($item['deadline'] ?? null),
                    'duplicate_of' => $this->duplicateOf($item['duplicate_of'] ?? null, $open),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Whether an item faces the way its own answer says it does.
     *
     * The direction is the whole difference between a task and a promise, and
     * the model gets it wrong in both ways. "Me manda as medidas" becomes the
     * promise "Receber as medidas" — the customer asking, filed as the customer
     * committing. And the salesperson's own question, never agreed to, becomes
     * the customer's promise to answer it, quoting the salesperson.
     *
     * The prompt's half of the fix is `reason`, a closed set of three asked for
     * *before* the list is chosen — the salesperson asking for something is
     * deliberately none of them. A first version asked for "actor" instead, and
     * the model satisfied it with "Obter as medidas", actor "vendedor": true of
     * any request turned around. A reason has to name who asked or who
     * promised, which is a fact about a message, and this reads it back against
     * the message:
     *
     * - **The reason against the list.** A "cliente_prometeu" filed as pending,
     *   or a request filed as a promise, contradicts itself. Neither reading is
     *   safe to write — moved to the other list it may still be the request
     *   nobody agreed to — so it is dropped.
     * - **The reason against who wrote the quote.** A customer's request or
     *   commitment quoted from the salesperson's message, or the salesperson's
     *   promise quoted from the customer's, is the model naming a reason the
     *   sentence does not carry.
     * - **A promise quoted from the salesperson, reason or not.** The customer
     *   commits in their own words — the second case above exactly, and
     *   it holds even for an answer that left `reason` out.
     *
     * A missing or unknown reason is not a contradiction and is let through:
     * refusing it would throw away every item of an answer that simply left the
     * field out. A note with no direction (`registro`) is never contradicted —
     * "cliente disse que paga segunda", typed after a call, is a promise in
     * somebody else's words, and the only kind there is.
     *
     * Dropping is the direction the prompt already prefers ("inventing a
     * commitment on a customer's behalf is worse than missing one"). A wrong
     * message index can cost a real item here, and that is the price.
     *
     * @param  array<string, mixed>  $item
     * @param  Collection<int, Interaction>  $window
     */
    private function facesTheRightWay(array $item, AgendaEntryKind $kind, Collection $window): bool
    {
        $reason = is_string($item['reason'] ?? null) ? self::REASONS[Str::lower(trim($item['reason']))] ?? null : null;

        $index = filter_var($item['message'] ?? null, FILTER_VALIDATE_INT);
        $source = $index !== false ? $window->get($index - 1) : null;

        $author = match (true) {
            (bool) $source?->inbound() => 'cliente',
            (bool) $source?->outbound() => 'vendedor',
            default => null,
        };

        if ($reason && $reason['kind'] !== $kind) {
            return false;
        }

        if ($reason && $author && $reason['author'] !== $author) {
            return false;
        }

        return ! ($kind === AgendaEntryKind::Promise && $author === 'vendedor');
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && filled(trim($value)) ? Str::squish($value) : null;
    }

    /**
     * The agenda entry the model says already covers this item, or null.
     *
     * Labelled `A3` in the prompt rather than `[3]`, because the messages are
     * numbered too and the two lists sit in the same prompt — a bare number
     * answered against the wrong list would point at a real row and mean
     * nothing. The `A` is accepted with or without, since the digit is the part
     * carrying the meaning and refusing `3` would throw away a correct answer
     * over its formatting.
     *
     * Out of range is null, the same call {@see messageId()} makes and for the
     * same reason — except that here the consequence runs the other way. A
     * wrong provenance is a link nobody can follow; a wrong duplicate is a
     * request thrown away, which is the failure this whole feature exists to
     * prevent. So anything that is not plainly an entry in the list it was
     * shown is read as "not a duplicate", and the net in
     * {@see RecordPendingRequests} is what catches it if it was.
     *
     * @param  Collection<int, AgendaEntry>  $open
     * @return ?int the existing entry's id
     */
    private function duplicateOf(mixed $label, Collection $open): ?int
    {
        if (! is_string($label) && ! is_int($label)) {
            return null;
        }

        if (! preg_match('/^\s*[Aa]?(\d+)\s*$/', (string) $label, $matches)) {
            return null;
        }

        $index = (int) $matches[1];

        return $index >= 1 && $index <= $open->count()
            ? $open[$index - 1]->getKey()
            : null;
    }

    /**
     * @param  Collection<int, Interaction>  $window
     */
    private function messageId(mixed $index, Collection $window): ?int
    {
        $index = filter_var($index, FILTER_VALIDATE_INT);

        if ($index === false || $index < 1 || $index > $window->count()) {
            return null;
        }

        return $window[$index - 1]->getKey();
    }

    /**
     * @param  Collection<int, Interaction>  $window
     * @param  Collection<int, AgendaEntry>  $open
     * @param  Collection<int, ConversationHighlight>  $highlighted
     */
    private function buildPrompt(Customer $customer, Collection $window, Collection $open, Collection $highlighted): string
    {
        $lines = [
            ($customer->isColleagueThread() ? 'Colega' : 'Cliente').": {$customer->name}",
            'Vendedor: '.($customer->assignedTo?->name ?? 'não atribuído'),
            'Hoje: '.now()->format('d/m/Y'),
        ];

        if ($open->isNotEmpty()) {
            $lines[] = "\nJá está na agenda do vendedor (não repita nada disto — "
                .'se um item seu já estiver aqui, devolva-o com "duplicate_of"):';

            foreach ($open as $position => $entry) {
                $when = $entry->due_date ? ' — '.$entry->whenLabel() : '';
                // Events are the only rows a change ("rescheduled",
                // "cancelled") may name, so the model has to be able to tell.
                $kind = $entry->kind === AgendaEntryKind::Event ? '(evento) ' : '';
                $lines[] = sprintf('[A%d] %s%s%s', $position + 1, $kind, $entry->title, $when);
            }
        }

        if ($highlighted->isNotEmpty()) {
            $lines[] = "\nJá destacado (não repita; se uma mensagem mostrar que deixou de valer, "
                .'ponha o rótulo em "resolved"):';

            foreach ($highlighted as $position => $highlight) {
                $lines[] = sprintf('[D%d] (%s) %s', $position + 1, $highlight->kind->value, $highlight->text);
            }
        }

        $lines[] = "\nMensagens (mais antigas primeiro):";

        // Where the last pass stopped. Null on a first reading, and then there
        // is nothing to mark — every message below is new by definition.
        $covered = $customer->pending_requests_covered_until;
        $marked = false;

        foreach ($window as $position => $interaction) {
            if (! $marked && $covered && $interaction->occurred_at->gt($covered)) {
                $lines[] = self::WATERMARK;
                $marked = true;
            }

            $when = $interaction->occurred_at->format('d/m/Y H:i');
            $type = $interaction->type->label();

            // The same vocabulary `ConversationInsightService` uses, and for the
            // same reason: a row with no direction is the salesperson's own
            // account of something, not the customer speaking, and reading it as
            // the customer would let a note about a call become a request the
            // customer never made.
            $who = match (true) {
                $interaction->outbound() => 'vendedor',
                $interaction->inbound() => 'cliente',
                default => 'registro',
            };

            $lines[] = sprintf('[%d] [%s] (%s, %s) %s', $position + 1, $when, $type, $who, $interaction->content);
        }

        return implode("\n", $lines);
    }
}
