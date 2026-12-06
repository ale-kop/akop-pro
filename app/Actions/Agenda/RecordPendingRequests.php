<?php

namespace App\Actions\Agenda;

use App\Actions\Conversation\RecordConversationHighlights;
use App\Actions\Deals\RecordDealFromConversation;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\AgendaEntry;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Services\PendingRequestService;
use App\Support\Assistant\Moment;
use App\Support\Conversation\ReadingClaim;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns "the customer is still waiting on something" into a line on the
 * salesperson's agenda.
 *
 * An Action rather than a method on the job, by this project's own rule: it is
 * several writes with a decision between them — resolve a deadline, write N
 * entries, move the watermark — and the watermark is the part that has to
 * happen whatever the answer was, which is exactly the kind of thing that gets
 * forgotten when it lives inside a `foreach`.
 *
 * **The watermark is the whole idempotency story.** `ScanPendingRequests` runs
 * every thirty minutes; without a mark saying how far the conversation has been
 * read, the same unanswered question would become a new task every half hour
 * until somebody answered it. It advances **whether or not anything was found**,
 * because "I read up to here" is a fact about the reading, not about the result.
 */
class RecordPendingRequests
{
    /**
     * How long a conversation has to have been quiet before it is read.
     *
     * A conversation still in progress is not a request without an answer — it
     * is a conversation, and a salesperson typing a reply right now does not
     * need a task telling them to.
     *
     * **It was 45, and 45 was the wrong end of the trade.** Stacked on a sweep
     * that ran every thirty minutes, a customer writing "pode ser a visita na
     * quinta às 10" waited between three quarters of an hour and an hour
     * and a quarter for it to reach the agenda — long enough that the person
     * who tested it assumed nothing had happened. What the product promises is
     * that the commitment is captured without anybody writing it down, and a
     * commitment captured an hour later has already been either acted on or
     * forgotten by hand.
     *
     * Ten is the same shape of decision, priced for responsiveness instead of
     * for calls: an exchange still moving is still quiet for less than ten
     * minutes, so an ordinary back-and-forth still collapses into one reading.
     * What it costs is a conversation with natural ten-to-forty-minute gaps,
     * which is now read in two or three passes instead of one. Each pass is a
     * model call, and each reads only what the watermark has not covered — so
     * the extra cost is per-pass overhead, not the same text paid for twice.
     * That is the number to watch if this ever runs at more than a handful of
     * sellers.
     *
     * **Moving this means moving the sweep's interval with it** — they are one
     * decision in two files, and `ScheduleTest` says so.
     */
    public const QUIET_MINUTES = 10;

    /**
     * How far back a first scan may look.
     *
     * Without it, the first run after this ships would read every conversation
     * in the database and hand every salesperson a morning of tasks from
     * threads that died months ago — the exact thing that makes somebody stop
     * reading a list. A conversation quiet for longer than this is not a
     * pending request; it is a stale customer, which is a different signal with
     * a different home (`DashboardOverviewService::needsFollowUp()`).
     *
     * It bounds every later run too, not just the first: a customer nobody has
     * written to in a month starts from here rather than from their watermark.
     */
    public const HORIZON_DAYS = 7;

    /**
     * The deadline for a request the customer put no date on.
     *
     * Three days is long enough not to be a false alarm on a Monday and short
     * enough that the thing is still true when it comes up. What a customer
     * *did* name usually wins — see {@see resolveDue()}.
     */
    public const DEFAULT_DUE_DAYS = 3;

    /**
     * How far out a quoted deadline may land before it stops being believable.
     *
     * `DueDate` rolls a date that has already gone by forward to **next year**,
     * and it is right to: somebody typing "15/09" on the 20th of September is
     * planning, not backdating. Quoted out of a conversation the same phrase
     * means the opposite — "10/09" said last Tuesday is the tenth that just
     * went — and the roll-forward turns it into a task due in 2027, sitting
     * silently at the bottom of the agenda forever.
     *
     * A quarter is generous for "when do you need this by" in a WhatsApp
     * thread, so anything past it is the roll-forward rather than a deadline,
     * and the entry falls back to D+3 like one with no date at all.
     */
    public const MAX_DEADLINE_DAYS = 90;

    /**
     * How far back the model is shown what is already written down.
     *
     * It is given entries whatever their state, not just the open ones. A task
     * the salesperson already ticked off is a request that was *handled*, and
     * the messages that produced it are still in the window — so hiding the
     * done ones is how a delivered proposal gets asked for a second time.
     */
    public const KNOWN_ENTRIES_DAYS = 30;

    /**
     * How much of two titles has to be the same word before the second one is
     * read as the first one restated.
     *
     * The sliding window is what makes this necessary. A long negotiation is
     * read again every time it falls quiet for ten minutes, over a window that
     * overlaps the last one — so the same commitment is extracted several
     * times, worded a little differently on each pass, and puts three lines on one
     * agenda:
     *
     *     Executar a instalação no galpão — hoje
     *     Realizar a instalação no galpão — domingo
     *     Realizar a instalação no galpão — domingo
     *
     * Until now the only thing standing against it was a sentence in the
     * prompt. {@see PendingRequestService} now asks for the decision instead of
     * for compliance, which is a real improvement and still a model deciding —
     * this is the half that holds when it decides wrong, and the two are
     * deliberately redundant because a silent duplicate is exactly the failure
     * that teaches somebody to stop reading the list.
     *
     * **0.80 was measured, not guessed**, on the Sørensen–Dice overlap of the
     * two titles' content words (see {@see tokens()}). Restatements score at or
     * above it: all three lines above are 1.00 against each other, "Enviar a
     * proposta revisada" against "Enviar proposta revisada" is 1.00, and the
     * threshold itself is "Ligar para o cliente" against "Ligar para o cliente
     * amanhã" at exactly 0.80. Genuinely different tasks stop at 0.667 —
     * "Enviar a proposta revisada" against "Enviar a proposta comercial",
     * "Ligar para o cliente" against "Ligar para a Marina". The gap between
     * 0.667 and 0.80 is the whole margin, and the threshold sits at the far
     * side of it because the two mistakes do not cost the same: a duplicate is
     * noise on a list, and a false positive is a customer's request silently
     * deleted.
     *
     * **That margin only exists because {@see VERBS} runs first, and the first
     * version of this shipped without it.** On the raw words, line 1 against
     * line 2 above scores 0.667 — the *same* score as "Enviar a proposta
     * revisada" against "Enviar a proposta comercial", which must be written.
     * No threshold separates those, and lowering this number to catch the
     * installation would have started deleting real requests. What splits them is
     * not how much they share but *where* they differ: a synonym verb over the
     * same object is one task, and the same verb over a different object is
     * two.
     *
     * `similar_text()` was tried first and rejected for a related reason: over
     * the same pairs it scores a genuinely different one at 0.78 and a real
     * restatement at 0.79, so there is no threshold there either. Characters in
     * common is the wrong question — two Portuguese imperatives about a
     * proposal share most of their letters whatever they ask for.
     * `PendingRequestScanTest::restatements()` holds every number above.
     *
     * What this still does not catch is a restatement with no word in common
     * ("Deixar tudo montado lá"). That one is the model's job, through
     * `duplicate_of`, and it is why both layers exist.
     */
    public const TITLE_OVERLAP = 0.80;

    /**
     * Words that carry no part of what a title asks for.
     *
     * Dropped before the overlap is measured, so that "Enviar a proposta" and
     * "Enviar proposta" are one title rather than two at 0.80. Deliberately
     * short and closed: every word here is a Portuguese article, preposition or
     * conjunction, and adding a verb ("enviar", "ligar") would start merging
     * requests that differ only in what is being sent.
     *
     * @var array<int, string>
     */
    private const FILLER = [
        'a', 'ao', 'aos', 'as', 'com', 'da', 'das', 'de', 'do', 'dos', 'e', 'em',
        'na', 'nas', 'no', 'nos', 'o', 'os', 'ou', 'para', 'pra', 'pro', 'que',
        'um', 'uma',
    ];

    /**
     * Verbs that name the same act, collapsed onto one word before two titles
     * are compared.
     *
     * This is the part that makes the measurement work at all, and
     * {@see TITLE_OVERLAP} carries the numbers proving it: without it the
     * repeated installation and a pair that must stay apart score identically.
     *
     * Infinitives only, because that is the shape the prompt asks for — "what
     * the salesperson has to do, imperative", and Portuguese writes that as an
     * infinitive. A conjugated title is already outside what the model is told
     * to return, and guessing at stems here would start merging words that are
     * not verbs at all.
     *
     * Deliberately short and closed, like {@see FILLER}, and for a sharper
     * reason: every entry merges two titles that differ *only* in that word, so
     * a pair added carelessly ("verificar" onto "confirmar", say — checking a
     * thing and confirming it are different acts) deletes real requests
     * silently. Each one here is a plain synonym in this domain, and the test
     * that would notice a bad addition is the "another …" half of
     * `PendingRequestScanTest::restatements()`.
     *
     * @var array<string, string>
     */
    private const VERBS = [
        'efetuar' => 'fazer',
        'executar' => 'fazer',
        'fazer' => 'fazer',
        'realizar' => 'fazer',
        'rodar' => 'fazer',

        'encaminhar' => 'enviar',
        'enviar' => 'enviar',
        'mandar' => 'enviar',

        'ligar' => 'ligar',
        'telefonar' => 'ligar',

        'agendar' => 'agendar',
        'marcar' => 'agendar',
    ];

    public function __construct(
        private readonly PendingRequestService $service,
        private readonly RecordDealFromConversation $deals,
        private readonly RecordConversationHighlights $highlights,
        private readonly RecordAppointments $appointments,
    ) {}

    /**
     * The customers whose conversation is worth reading right now.
     *
     * Three conditions, and each one is a way this gets expensive or wrong:
     * somebody has to be assigned (an entry nobody sees is a row, not a
     * reminder); there has to be an inbound message this has not read yet; and
     * the conversation has to have stopped moving.
     *
     * It lives here rather than in the command because the constants it reads
     * are the same ones {@see handle()} re-checks — the command selects and the
     * job runs minutes later, and two copies of "quiet" would drift into a job
     * that reads conversations still in progress.
     */
    public static function candidates(): Builder
    {
        $floor = now()->subDays(self::HORIZON_DAYS);
        $settled = now()->subMinutes(self::QUIET_MINUTES);

        // Colleague threads too: a task a colleague gives is a task (README,
        // "Colleague conversations"). A system scan, past the customer scope.
        return Customer::withoutGlobalScope(Customer::THREADS_SCOPE)
            ->whereNotNull('assigned_to')
            // The seller's line, both times: a message on another seller's line
            // is not this customer's to read, and must not hold its scan back.
            ->whereHas('interactions', fn (Builder $message) => $message
                ->onItsSellersLine()
                ->where('metadata->direction', 'in')
                ->where('occurred_at', '>', $floor)
                ->where('occurred_at', '<=', $settled)
                ->where(fn (Builder $unread) => $unread
                    ->whereNull('customers.pending_requests_covered_until')
                    ->orWhereColumn('interactions.occurred_at', '>', 'customers.pending_requests_covered_until')))
            ->whereDoesntHave('interactions', fn (Builder $message) => $message
                ->onItsSellersLine()
                ->where('occurred_at', '>', $settled));
    }

    /**
     * @return int how many entries were created
     */
    public function handle(Customer $customer): int
    {
        // Held by the standing-facts backfill right now: the watermark stays
        // where it is, and the next sweep reads these same messages.
        [, $written] = ReadingClaim::run($customer, fn () => $this->read($customer));

        return $written ?? 0;
    }

    private function read(Customer $customer): int
    {
        $window = $this->window($customer);

        if ($window->isEmpty()) {
            return 0;
        }

        // Nothing here the watermark has not already covered means this is a
        // duplicate dispatch, and the queue can genuinely produce one: a backlog
        // stretching past the sweep's own interval lets run N+1 select the same
        // candidate before run N's job has moved the mark. The second job must
        // cost nothing — without this it would pay a full model call to be told
        // about requests that are already on the agenda.
        if ($customer->pending_requests_covered_until?->gte($window->last()->occurred_at)) {
            return 0;
        }

        // Re-checked here and not trusted from the command: minutes pass on a
        // queue, and a customer who wrote again in the meantime is mid
        // conversation. Returning without moving the watermark leaves the whole
        // exchange for the next sweep, which is the right answer — reading half
        // of it now would spend a call on a question that has not been asked
        // yet.
        if ($window->last()->occurred_at->gt(now()->subMinutes(self::QUIET_MINUTES))) {
            return 0;
        }

        $known = $this->known($customer);

        // Read before the watermark moves at the bottom: it is what says which
        // of the messages below a previous pass has already turned into entries.
        $covered = $customer->pending_requests_covered_until;

        $reading = $this->service->read($customer, $window, $known, $this->highlighted($customer));

        // Grown as it goes, so that two near-identical items in one answer are
        // caught by each other and not only by what was already on the agenda.
        // The model is capped per list but the two lists are merged, and one
        // conversation has produced the same sentence in both.
        $seen = $known->all();
        $written = 0;

        foreach ($reading->entries as $request) {
            $match = $this->alreadyOnTheAgenda($request, $seen, $known);

            if ($match) {
                $this->bringForward($match, $request);

                // Either the commitment is already waiting on the agenda, or
                // this is a sentence a previous pass already read. Neither is
                // a new line: {@see stillWaiting()} and {@see rereads()} say why.
                if ($this->stillWaiting($match, $request) || $this->rereads($request, $window, $covered)) {
                    continue;
                }
            }

            // What is left is a commitment somebody already finished or threw
            // away, or a task beside a promise, and a new message about one of
            // those is information. The row says what it looks like a copy of,
            // which keeps it off the aggregate read-outs and in front of the
            // one person who can settle it.
            $seen[] = $this->write($customer, $request, $match);
            $written++;
        }

        // The third thing this pass concludes, written by its own action: what
        // the conversation is a negotiation *about*. Deliberately after the
        // entries and before the watermark — a failure here leaves the
        // conversation unread rather than half-recorded, same bargain the
        // watermark's own placement makes.
        // A colleague thread is never a negotiation; its reading asks for none.
        if (! $customer->isColleagueThread()) {
            $this->deals->handle($customer, $reading->deal);

            // The fourth: what stood out. Same placement and same bargain.
            $this->highlights->handle($customer, $reading);

            // The fifth: what both sides scheduled, and what a later message
            // moved or called off (docs-and-specs/scan-appointments.md).
            $written += $this->appointments->handle($customer, $reading);
        }

        // Always, and last. Written after the entries so a failure in the middle
        // leaves the conversation unread rather than silently forgotten — the
        // sweep repeats, which costs a call, instead of dropping a request
        // nobody will ever be told about again.
        $customer->update([
            'pending_requests_covered_until' => $window->last()->occurred_at,
        ]);

        return $written;
    }

    /**
     * What earlier readings found that still holds, newest first — shown to
     * the model so it can say one no longer does, and so it does not write the
     * same thing again from a newer message.
     *
     * @return Collection<int, ConversationHighlight>
     */
    private function highlighted(Customer $customer): Collection
    {
        if ($customer->isColleagueThread()) {
            return collect();
        }

        // The same newest-per-kind the page shows, so whatever a salesperson
        // reads there is something a later message can resolve. A flat
        // "newest eight" let objections push the standing facts out of view,
        // where nothing could ever resolve them.
        return ConversationHighlight::newestPerKind(ConversationHighlight::query()
            ->where('customer_id', $customer->getKey())
            ->current()
            // When each was said: a "resolved" counts only from a newer message.
            ->with('interaction:id,occurred_at')
            ->get());
    }

    /**
     * The tail of the conversation, oldest first.
     *
     * Deliberately **not** limited to what is new since the watermark. A request
     * only reads as unanswered next to whatever the salesperson said after it,
     * and that reply is usually already behind the mark. What the watermark
     * decides is whether to read at all; what stops an old request being written
     * twice is {@see known()}.
     *
     * @return Collection<int, Interaction>
     */
    private function window(Customer $customer): Collection
    {
        return Interaction::where('customer_id', $customer->getKey())
            ->onTheSellersLine($customer)
            ->where('occurred_at', '>', now()->subDays(self::HORIZON_DAYS))
            ->select(['id', 'occurred_at', 'type', 'content', 'metadata'])
            ->latest('occurred_at')
            ->limit(PendingRequestService::MESSAGES_READ)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * What the salesperson already has written down, **including what they
     * threw away**.
     *
     * `withTrashed()` is the whole reason soft deletes were worth adding here.
     * Deleting an automatic entry is how somebody disagrees with it, and a
     * rejected suggestion hidden from this list is a rejected suggestion the
     * next sweep offers again — half an hour later, then again after that.
     * Being told twice about something you already dismissed is how a list
     * stops being read, which is the failure this whole feature is built to
     * avoid.
     *
     * It is the same argument the existing comment on {@see KNOWN_ENTRIES_DAYS}
     * makes about *completed* entries, one step further: a ticked-off task is a
     * request that was handled, and a deleted one is a request that was never
     * real. Both are answers, and both stop the question being asked again.
     *
     * It has two readers now: the prompt, which numbers these `A1`, `A2`, …, and
     * {@see alreadyOnTheAgenda()}, which measures a proposed item against them.
     * Both want the same list for the same reason — an entry somebody threw
     * away must not come back, so a *match* against a deleted entry is never a
     * reason to look further. Out of a re-read sentence it writes nothing
     * ({@see rereads()}); out of a new message it is written flagged, and the
     * panel says the entry it repeats was deleted.
     *
     * @return Collection<int, AgendaEntry>
     */
    private function known(Customer $customer): Collection
    {
        return AgendaEntry::withTrashed()
            ->where('customer_id', $customer->getKey())
            ->where('created_at', '>', now()->subDays(self::KNOWN_ENTRIES_DAYS))
            ->orderBy('due_date')
            ->get();
    }

    /**
     * The entry this item is already written down as, or null.
     *
     * Three ways of being the same thing, and they are deliberately redundant.
     * `duplicate_of` is the model's own answer about an agenda it was shown
     * numbered, which reaches restatements with no words in common; the text
     * measure below reaches the ones it wrings its hands over. Either is enough,
     * and neither is trusted to be the only one.
     *
     * The third is the only one that is not a judgement: **the same source
     * message, in the same direction**. The model quotes the sentence it read
     * verbatim, so a pass that re-reads it points at the same `Interaction` —
     * and that is what the repeats the other two miss have in common. "Agendar
     * data e horário para medir a sala" against "Agendar e realizar medição da
     * sala comercial do cliente" is far under {@see TITLE_OVERLAP} and the model
     * may not name it, while both came out of one message.
     *
     * It is measured against `$known` only, never against what this pass has
     * just written. One message can carry two requests ("me manda a proposta e
     * o contrato"), and a single answer returning both is the model reading
     * them apart on purpose; the signal means something only across passes,
     * where the second item is the first one read again. The kind has to match
     * for the same reason in the other direction: "vou falar com o sócio, e me
     * manda a proposta" is a promise and a task out of one sentence.
     *
     * @param  array{kind: AgendaEntryKind, title: string, interaction_id: ?int, duplicate_of: ?int}  $request
     * @param  array<int, AgendaEntry>  $seen
     * @param  Collection<int, AgendaEntry>  $known
     */
    private function alreadyOnTheAgenda(array $request, array $seen, Collection $known): ?AgendaEntry
    {
        foreach ($seen as $entry) {
            if ($request['duplicate_of'] !== null && $request['duplicate_of'] === $entry->getKey()) {
                return $entry;
            }
        }

        if ($request['interaction_id'] !== null) {
            $sameSentence = $known->first(fn (AgendaEntry $entry) => $entry->interaction_id === $request['interaction_id']
                && $entry->kind === $request['kind']);

            if ($sameSentence) {
                return $sameSentence;
            }
        }

        foreach ($seen as $entry) {
            if ($this->restates($request['title'], [$entry->title])) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * A deadline that moved **closer** moves the entry; one that moved out does
     * not.
     *
     * This is the one thing a discarded duplicate is allowed to change, and the
     * asymmetry is the whole design. An installation is booked for Sunday, then
     * the customer says today is fine too — read on a later pass, as a
     * restatement of the entry already there. Dropping it outright leaves the
     * salesperson a task due Sunday for something the customer expects today,
     * which is the failure the feature exists to prevent, not a tidier agenda.
     *
     * Moving it the other way is refused on purpose. A customer pushing a date
     * out is something the seller should hear in the customer's own words, not
     * find as an agenda that quietly relaxed — and until {@see quoted()}
     * counted a phrase from the day it was said, "domingo" re-read a week later
     * was *next* Sunday, so an entry accepting later dates would have walked
     * itself forward for as long as the conversation was read.
     *
     * Four more conditions, each closing a way of overwriting an answer
     * somebody already gave: the day has to be one the customer actually
     * **named** (never the D+3 fallback, which is not information); the entry
     * has to be one the scan itself wrote and still live — `known()` carries
     * completed and deleted entries on purpose, and rescheduling one of those
     * is arguing with a salesperson who has already replied; and it has to be
     * of the item's own kind. The text match ignores the kind, and "te mando o
     * CNPJ amanhã" is the customer's promise, not an earlier day for the
     * seller's own task about the CNPJ.
     *
     * @param  array{kind: AgendaEntryKind, deadline: ?string, said_on: ?Carbon}  $request
     */
    private function bringForward(AgendaEntry $entry, array $request): void
    {
        if ($entry->source !== AgendaEntrySource::Auto || $entry->done || $entry->trashed() || $entry->kind !== $request['kind']) {
            return;
        }

        [$date, $time] = $this->quoted($request['deadline'], $request['said_on']);

        if (! $date || ! $entry->due_date || $date->gte($entry->due_date)) {
            return;
        }

        $entry->update(['due_date' => $date, 'start_time' => $time]);
    }

    /**
     * Whether the entry this item matches is still there to be done, in the
     * same direction.
     *
     * Decided by the owner on 2026-11-09: a request already on the agenda got a
     * second line because the seller answered "vou fazer" in a newer message. A
     * commitment already waiting on the agenda gains nothing from a second
     * line, and the question the flag asks is one nobody should have to answer
     * about it. All a newer message can add is an earlier day, which
     * {@see bringForward()} has already taken.
     *
     * The cost was accepted knowingly: a genuinely new request that one of the
     * three signals mistakes for the open one is not written.
     *
     * The kind has to match because the text measure ignores it: a task and a
     * promise with the same title are two people owing each other something.
     *
     * @param  array{kind: AgendaEntryKind}  $request
     */
    private function stillWaiting(AgendaEntry $match, array $request): bool
    {
        return ! $match->done && ! $match->trashed() && $match->kind === $request['kind'];
    }

    /**
     * Whether this item was built out of a message a previous pass already
     * read.
     *
     * **A match here is not written whatever state the entry is in, and that
     * reverses the rule the duplicate column shipped with.** That rule was "write every
     * reading and flag the suspicious ones", on the argument that a wrong
     * suppression deletes a request silently while a duplicate is a line
     * somebody deletes in a second. Production showed what it costs: the
     * prompt asks the model to *return* a repeat with `duplicate_of` rather
     * than leave it out, every pause in a conversation is a pass, and so every
     * pass wrote one more line per commitment still in the window. One
     * customer's agenda reached twelve lines for five commitments — each an
     * "is this a repeat?" question the salesperson had to answer, again after
     * the next pause.
     *
     * Restricting the drop to a re-read sentence is what keeps the original
     * argument mostly true. A message at or before the watermark was in the
     * previous pass's window — the window only ever slides forward — so that
     * pass already had its chance to write whatever it asks for, and an item
     * out of it that matches what was written is that same item again. The
     * risk left is narrow and was accepted knowingly: a second request in an
     * old sentence that the previous pass missed *and* that one of the three
     * signals mistakes for the first is not written.
     *
     * A first reading has no watermark, so nothing is a re-read in it, and an
     * item whose message the model could not point at has no provenance to
     * judge by.
     *
     * It also closes a loop the flag could not: a match against an entry
     * somebody deleted. Written, it came back as a fresh-looking line on the
     * next pause, however many times it was thrown away.
     *
     * @param  array{interaction_id: ?int}  $request
     * @param  Collection<int, Interaction>  $window
     */
    private function rereads(array $request, Collection $window, ?Carbon $covered): bool
    {
        if (! $covered || $request['interaction_id'] === null) {
            return false;
        }

        $source = $window->firstWhere('id', $request['interaction_id']);

        return $source !== null && $source->occurred_at->lte($covered);
    }

    /**
     * Whether this title is one of these already, worded differently.
     *
     * The second of the two defences against the same commitment landing on the
     * agenda twice, and the one that does not depend on the model having agreed
     * it was a duplicate — {@see TITLE_OVERLAP} carries the measurement and the
     * argument for the number.
     *
     * Nothing here can throw: it is `preg_replace` and array arithmetic over two
     * strings, with no I/O and no model, which is the point of having it behind
     * one that can be wrong. So there is no `rescue()` around it — one would
     * read as a hazard that is not there.
     *
     * @param  array<int, string>  $known
     */
    private function restates(string $title, array $known): bool
    {
        $tokens = $this->tokens($title);

        if ($tokens === []) {
            return false;
        }

        foreach ($known as $existing) {
            $other = $this->tokens($existing);

            if ($other === []) {
                continue;
            }

            $shared = count(array_intersect($tokens, $other));

            if (2 * $shared / (count($tokens) + count($other)) >= self::TITLE_OVERLAP) {
                return true;
            }
        }

        return false;
    }

    /**
     * A title reduced to the set of words that say what it asks for.
     *
     * Accents go because "migração" and "migracao" are the same word and a model
     * writes both; case goes for the same reason; punctuation goes because a
     * trailing "?" is not a difference. Repeats collapse to one — the measure is
     * over sets, and a title saying "proposta" twice is not twice as much about
     * proposals.
     *
     * A title made of nothing but filler ("para o cliente") survives as its own
     * words rather than as an empty set, so that it is compared rather than
     * matched against everything.
     *
     * Synonymous verbs collapse onto one word last, which is the step that
     * makes the threshold mean anything — {@see VERBS}.
     *
     * @return array<int, string>
     */
    private function tokens(string $title): array
    {
        $plain = preg_replace('/[^a-z0-9 ]+/', ' ', Str::lower(Str::ascii($title)));

        $words = preg_split('/\s+/', trim((string) $plain), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $content = array_diff($words, self::FILLER) ?: $words;

        return array_values(array_unique(array_map(
            fn (string $word) => self::VERBS[$word] ?? $word,
            $content,
        )));
    }

    /**
     * @param  array{kind: AgendaEntryKind, title: string, description: ?string, quote: ?string, interaction_id: ?int, said_on: ?Carbon, deadline: ?string, duplicate_of: ?int}  $request
     */
    private function write(Customer $customer, array $request, ?AgendaEntry $duplicateOf): AgendaEntry
    {
        [$due, $time] = $this->resolveDue($request['deadline'], $request['said_on']);

        return $customer->agendaEntries()->create([
            // A suspicion, and the row says so rather than disappearing over
            // it. Deliberately not set from an entry that is itself flagged:
            // the chain would grow a link per pass and the panel would have to
            // walk it to name the original.
            'duplicate_of_id' => $duplicateOf?->duplicate_of_id ?? $duplicateOf?->getKey(),
            // Nobody created it, and that is a fact worth being able to read
            // back. `source` is what says so; a null `created_by` on its own
            // also means "the author was force-deleted".
            'created_by' => null,

            // Decided by the service, from which of the two lists the item came
            // out of, and never re-derived here — the direction is the whole
            // difference between a task the salesperson owes and a promise they
            // are owed, and inferring it a second time from the interaction's
            // direction would be a second answer able to disagree with the
            // first.
            'kind' => $request['kind'],
            'title' => Str::limit($request['title'], 255, ''),
            'description' => $this->describe($request),
            'due_date' => $due,
            'due_quoted' => $this->quoted($request['deadline'], $request['said_on'])[0] !== null,
            'start_time' => $time,
            'source' => AgendaEntrySource::Auto,
            'interaction_id' => $request['interaction_id'],
        ]);
    }

    /**
     * The customer's own words go into the description, in quotes.
     *
     * It is the difference between a task somebody can act on and one they have
     * to go and verify. `interaction_id` links to the message, but a message can
     * be deleted and the description is what survives — and reading the sentence
     * that produced the task is how a salesperson decides in two seconds whether
     * the machine understood.
     *
     * @param  array{description: ?string, quote: ?string}  $request
     */
    private function describe(array $request): ?string
    {
        $description = trim((string) $request['description']);
        $quote = trim((string) $request['quote']);

        if ($quote !== '') {
            $description = trim($description."\n\n“{$quote}”");
        }

        return $description === '' ? null : $description;
    }

    /**
     * What the customer said, or three days from now.
     *
     * The phrase is parsed by {@see Moment}, never by the model — the whole
     * argument is in `DueDate`'s docblock, and it applies twice as hard here
     * because nobody is reading the answer back before it is written.
     *
     * The plausibility window is the one thing this adds on top of that parser,
     * and {@see MAX_DEADLINE_DAYS} says why: the same roll-forward that makes a
     * *typed* date right makes a *quoted* one land a year out.
     *
     * The hour is kept either way. An hour is never ambiguous about which year
     * it is in, so there is nothing for the window to protect it from.
     *
     * @param  ?Carbon  $saidOn  the day the sentence was sent, see {@see quoted()}
     * @return array{0: Carbon, 1: ?string}
     */
    private function resolveDue(?string $deadline, ?Carbon $saidOn): array
    {
        [$date, $time] = $this->quoted($deadline, $saidOn);

        return [$date ?? now()->addDays(self::DEFAULT_DUE_DAYS)->startOfDay(), $time];
    }

    /**
     * The day and hour the customer actually named, with the day dropped when
     * it is not believable.
     *
     * **Counted from the day the sentence was sent**, as a highlight's day and
     * an appointment's are — never from today. The two are the same day on
     * nearly every pass, since a conversation is read minutes after it goes
     * quiet; they are not on a first reading, which has no watermark and reaches
     * a week back, nor for a customer whose watermark fell behind the horizon.
     * Read against today, "te respondo amanhã" sent on Saturday and first read
     * on Tuesday landed on Wednesday — a day the customer never named — and the
     * same phrase re-read on later passes kept landing further out. A deadline
     * that has already gone by is kept: the promise was for Sunday, Sunday
     * passed, and that is exactly what "Para decidir hoje" exists to ask about.
     *
     * Split out of {@see resolveDue()} because {@see bringForward()} needs the
     * difference that method throws away: a date it invented is not a reason to
     * move anything, and D+3 is indistinguishable from a real deadline once the
     * fallback has been applied.
     *
     * The hour survives an unbelievable day, which is the behaviour this always
     * had — an hour is never ambiguous about which year it is in, so there is
     * nothing for the window to protect it from.
     *
     * A bare hour still ahead when it was said is that day
     * ({@see Moment::parseSaidAt()}): "18h" said in the afternoon is today, not
     * the three-day guess with 18:00 attached.
     *
     * @param  ?Carbon  $saidOn  null for an item whose message the model could not point at
     * @return array{0: ?Carbon, 1: ?string}
     */
    private function quoted(?string $deadline, ?Carbon $saidOn): array
    {
        [$date, $time] = match (true) {
            blank($deadline) => [null, null],
            $saidOn !== null => Moment::parseSaidAt($deadline, $saidOn),
            default => Moment::parse($deadline),
        };

        return [
            $date && $date->lte(now()->addDays(self::MAX_DEADLINE_DAYS)) ? $date : null,
            $time,
        ];
    }
}
