<?php

namespace App\Jobs;

use App\Enums\InsightSource;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Services\ConversationInsightService;
use App\Services\Customers\Dossier;
use App\Support\Tenancy;
use App\Support\Usage\UnaskedReadBudget;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Throwable;

/**
 * Same tenancy shape as every job here: the worker has no request,
 * so `conversation_insights` (under RLS) is unreachable without entering the
 * tenant explicitly first.
 */
class AnalyzeConversationHistory implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    /**
     * The debounce window — a true one, not a fixed batching slice: every
     * new message pushes it forward (see queueFor()'s touch() and
     * generate()'s self-reschedule), so the run only actually happens once
     * the conversation has been quiet for this long. WhatsApp delivers one
     * webhook per message, close to real time — without this, an hour-long
     * back-and-forth would mean close to one AI call per message; with it,
     * the whole hour collapses into a single call once the customer stops
     * typing, however long that takes.
     *
     * 20 minutes trades some freshness for fewer calls on a chatty customer.
     * {@see Dossier::for()} is what backstops the freshness side — it calls
     * runNow() before reading, so somebody about to act never reads a summary
     * up to 20 minutes stale. That backstop is now
     * the caller's to decline: it is a second inline model call, and a caller
     * with a person waiting on it passes `refresh: false` and takes the
     * summary as it stands.
     */
    public const DEBOUNCE_MINUTES = 20;

    /**
     * How much has to be new before the conversation is read again.
     *
     * The debounce above collapses a *burst*, and only a burst: two messages
     * twenty-five minutes apart are two quiet windows, so they were two model
     * calls. That is the ordinary rhythm of selling over WhatsApp rather than
     * an edge case, which is why this was the largest line in the meter — a
     * customer answering "ok" bought a full re-summarization of a conversation
     * that had not meaningfully moved, and the output is the expensive half
     * because the model rewrites the whole summary every time.
     *
     * Three because the read is a rolling one. It is not answering a question
     * somebody asked; it is keeping topics and tone current, and
     * neither turns on a single message. What it costs is that the panel
     * can sit up to two messages behind — which it says out loud, in the
     * "Baseado nas conversas até …" line it already carried.
     *
     * The threshold is deliberately on the *count* and not on how much was
     * written. "Podemos fechar por 40 mil" is nine words and changes
     * everything; a rule reading length would have to guess which nine words
     * those were, and guessing wrong is how a threshold starts dropping the
     * messages that mattered.
     */
    public const MIN_NEW_INTERACTIONS = 3;

    /**
     * The escape hatch, and the reason the threshold cannot strand anything.
     *
     * A conversation that stops one or two messages short of the threshold
     * would otherwise keep them out of the summary for as long as it stays
     * quiet. So a smaller batch still gets read once its oldest uncovered
     * message has waited this long: the saving is in collapsing messages that
     * arrive close together, and there is nothing left to collapse a day later.
     *
     * Evaluated when a message arrives, not on a clock of its own — there is no
     * sweep here and deliberately so. The two backstops that cover the tail are
     * the next message, whenever it comes, and `runNow()`, which ignores all of
     * this for a caller that can afford to wait for the read inline.
     */
    public const STALE_AFTER_HOURS = 24;

    /**
     * How long a `processing` row may go unchanged before it is taken for dead.
     *
     * A retry resumes its own row, so what this catches is the row nothing will
     * come back for: a `runNow()` whose process was killed. Thirty minutes
     * clears the slowest honest case, three attempts each waiting out the
     * queue's 300-second `retry_after`, and the row is only looked at when
     * something wants to start a new read.
     */
    public const STUCK_AFTER_MINUTES = 30;

    /**
     * How long one run keeps starting new chunks.
     *
     * A chunk may take the model's whole 90 seconds, so one started at this
     * mark still ends inside the job's 120. A history that does not fit carries
     * on in a new job, which also lets other work in between: the longest one
     * in production was 2,434 messages, more than sixty chunks.
     */
    public const WORK_SECONDS = 25;

    /** How many reads in a row may fail before the sweep stops starting more. */
    public const FAILURES_BEFORE_THE_SWEEP_STOPS = 3;

    /**
     * This run picks up a read its previous run left unfinished. Not promoted
     * into the constructor: a job queued before this existed unserializes with
     * the default, where a promoted readonly would be left uninitialized.
     */
    public bool $continuing = false;

    /**
     * This run inherits nothing: "Reler do zero" (`rereadFromScratch()`). Same
     * reason as `$continuing` for not being promoted.
     *
     * **Not the only word on it: the row's `from_scratch` is.** A reset can
     * take over a debounced `pending` row whose own delayed job is still
     * queued, and whichever job reaches the row first is the one that reads
     * it. Deciding by this flag alone let the old job win and read
     * incrementally, inheriting the wrong summary, while the reset's job found
     * the row done — and the row said `from_scratch` (roast of 2026-11-12).
     * So every decision reads {@see isFresh()}.
     */
    public bool $fresh = false;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $insightId,
    ) {}

    /**
     * Queues a rolling re-read of the customer's conversation history — the
     * panel has no manual "Gerar"/"Atualizar" button of its own; this is the
     * only way one gets triggered (see RecordWhatsAppEvent).
     *
     * A row already 'pending' means a run is scheduled but has not started —
     * touch() bumps its updated_at, which generate() reads as "the quiet
     * window moved, wait longer" when it wakes up. A row 'processing' is
     * already reading the database right now: whatever just landed either
     * gets swept into that read or starts the next cycle once it finishes.
     * Either way, no second job is queued.
     */
    public static function queueFor(Customer $customer): void
    {
        // The insight has one reader, the recommendation, and a colleague
        // thread has neither (README, "Colleague conversations"). One check
        // here holds every writer that queues it.
        if ($customer->isColleagueThread()) {
            return;
        }

        $existing = static::inFlight($customer);

        if ($existing) {
            if ($existing->status === 'pending') {
                $existing->touch();
            }

            return;
        }

        // Nothing worth paying to re-read yet. No row is created, which is the
        // whole reason the check lives here rather than in the job: a row is
        // what the panel polls, so a job that decided this *after* one existed
        // would leave `poll-slot.js` spinning on "Lendo o histórico…" until the
        // threshold was met. Declining before there is a row leaves the
        // previous summary on screen with its own coverage date under it,
        // which is both cheaper and more honest than a spinner.
        if (! static::worthReading($customer)) {
            return;
        }

        $insight = $customer->conversationInsights()->create([
            'content' => null,
            'status' => 'pending',
            'generated_by' => InsightSource::AI,
            'model_version' => config('services.conversation_insight.provider').'/'.config('services.conversation_insight.model'),
        ]);

        static::dispatch($customer->organization_id, $insight->id)
            ->delay(now()->addMinutes(self::DEBOUNCE_MINUTES));
    }

    /**
     * Is there enough new conversation to be worth a model call?
     *
     * Counted from the same mark the read itself works from
     * (`ConversationInsightService::unread()`, by arrival), so this asks
     * exactly the question the next prompt would be built around, and a first
     * read for a customer with no summary yet counts their whole history.
     */
    private static function worthReading(Customer $customer): bool
    {
        $covered = ConversationInsight::where('customer_id', $customer->getKey())
            ->whereNotNull('content')
            ->latest('created_at')
            ->first()
            ?->content;

        $uncovered = ConversationInsightService::unread($customer->interactions()->onTheSellersLine($customer)->getQuery(), $covered);

        $count = (clone $uncovered)->count();

        if ($count >= self::MIN_NEW_INTERACTIONS) {
            return true;
        }

        // A note somebody took the trouble to log is the opposite of the
        // trailing "ok" the threshold exists to ignore.
        if ((clone $uncovered)->whereIn('metadata->source', [Interaction::SOURCE_MANUAL, Interaction::SOURCE_ASSISTANT])->exists()) {
            return true;
        }

        if ($count === 0) {
            return false;
        }

        // One or two messages, read anyway once the older of them has waited
        // out the window there was nothing left to collapse them into.
        $oldest = (clone $uncovered)->min('occurred_at');

        return Carbon::parse($oldest)->lessThanOrEqualTo(now()->subHours(self::STALE_AFTER_HOURS));
    }

    /**
     * Skips the debounce window entirely and reads the conversation right
     * now — for the one moment staleness actually matters: somebody about to
     * act on what the dossier says (see Dossier::for()). Reuses
     * whatever row the debounce mechanism already has going (touching a
     * pending one is unnecessary here since it is about to run anyway; a
     * run already 'processing' is left alone — no second read of the same
     * data), and its own ConversationInsightService call is a fast no-op
     * when there is nothing new since the last read, so calling this on
     * every dossier request is cheap, not just safe.
     */
    public static function runNow(Customer $customer): void
    {
        $existing = static::inFlight($customer);

        if ($existing?->status === 'processing') {
            return;
        }

        // Somebody is waiting on this read, so no budget may cancel it.
        $insight = static::takeOver($customer, $existing, ['budgeted' => false]);

        // A worker started the row between the lookup and now, or does so
        // between the takeover and here: it is reading already, and a second
        // read of the same rows would only race it (third round, 2026-11-12).
        if (! $insight || ! static::start($insight)) {
            return;
        }

        // Already in hand — avoids run()'s otherwise-lazy load of a relation
        // that CLAUDE.md's own strict-mode note warns does not get caught on
        // a single-row fetch like this one.
        $insight->setRelation('customer', $customer);

        // No queue stands behind this call, so no retry and no `failed()`: left
        // on `processing`, the row would refuse every later read.
        try {
            (new static($customer->organization_id, $insight->id))->run(app(ConversationInsightService::class), $insight);
        } catch (Throwable $exception) {
            $insight->update(['status' => 'failed']);

            throw $exception;
        }
    }

    /**
     * "Reler do zero": a read that inherits nothing from the summary on record
     * and walks the whole history again, queued now rather than debounced.
     *
     * The rolling read treats the previous summary as ground truth and
     * contradicts it only for a seller's note that corrects it
     * (`ConversationInsightService::INSTRUCTIONS`, "Corrections"), so a wrong
     * sentence nobody noted is carried forward on every later read. This is
     * the lever against that. A reset, not a per-claim correction —
     * that would need claims tied to messages, which the read does not write.
     *
     * A run already `processing` is left alone: it is reading right now and a
     * second one would race it on the same rows. A `pending` row (a debounce
     * waiting out its window) is taken over, so its delayed job finds it done
     * and no-ops. The row's `content` is left null on purpose: `run()` reads
     * its own row's content as progress, and a marker there would be handed to
     * the walk as state — which is why the marker is a column, `from_scratch`,
     * what the weekly rebuild reads to know when a customer was last rebuilt.
     *
     * Also the daily rebuild's way in (`assistant:rebuild-conversation-reads`),
     * so a seller's reset counts as that week's rebuild and the other way round.
     * Returns whether a read was started.
     *
     * **`$budgeted` (the rebuild) never takes a row over.** A pending row is
     * a read some message asked for, which no budget caps; were the rebuild to
     * take it and then stop for the budget, that read would be gone with it.
     * So the rebuild leaves any read in flight alone and comes back the next
     * day, and a row it creates is only ever its own, marked `budgeted`.
     *
     * **A person's reset un-budgets what it takes over.** Taking over the
     * rebuild's pending row, it clears `budgeted` on the row, so whichever of
     * the two jobs reaches it reads it and neither cancels it (second roast,
     * 2026-11-12). The budget lives on the row, not the job, for that reason.
     */
    public static function rereadFromScratch(Customer $customer, bool $budgeted = false): bool
    {
        if ($customer->isColleagueThread()) {
            return false;
        }

        // An abandoned run is about to become a failure (`inFlight()` turns it
        // into one), and for the rebuild that failure may be the one that stops
        // it: settle it and leave the customer for tomorrow's count rather than
        // starting a read the count would have refused (third round).
        if ($budgeted && ($row = static::rowInFlight($customer)) && static::abandoned($row)) {
            static::inFlight($customer);

            return false;
        }

        $existing = static::inFlight($customer);

        if ($existing?->status === 'processing' || ($budgeted && $existing)) {
            return false;
        }

        $insight = static::takeOver($customer, $existing, ['from_scratch' => true, 'budgeted' => $budgeted]);

        if (! $insight) {
            return false;
        }

        $job = new static($customer->organization_id, $insight->id);
        $job->fresh = true;

        dispatch($job);

        return true;
    }

    /**
     * The pending row a caller is about to run, with `$attributes` on it — a
     * new one when there is none or the one found was cancelled meanwhile, and
     * null when the one found has started meanwhile: a read is already under
     * way, and the caller backs off rather than starting a second one beside
     * it (third round, 2026-11-12).
     *
     * Conditional, not a load-then-update: a budgeted job may be cancelling
     * the same row at that moment (`run()` soft-deletes it with a matching
     * condition), and a write to a row already cancelled would hand the caller
     * a read that never happens.
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function takeOver(Customer $customer, ?ConversationInsight $existing, array $attributes): ?ConversationInsight
    {
        if ($existing && ConversationInsight::whereKey($existing->id)->where('status', 'pending')->update($attributes) === 1) {
            return $existing->refresh();
        }

        if ($existing && ConversationInsight::whereKey($existing->id)->where('status', 'processing')->exists()) {
            return null;
        }

        return $customer->conversationInsights()->create([
            'content' => null,
            'status' => 'pending',
            'generated_by' => InsightSource::AI,
            'model_version' => config('services.conversation_insight.provider').'/'.config('services.conversation_insight.model'),
            ...$attributes,
        ]);
    }

    /**
     * Moves a pending row to processing, atomically, and says whether this
     * caller is the one that did. Two jobs can point at one row — a reset's and
     * the debounce's, or `runNow()` and a worker — and only the one that wins
     * this reads it; the other finds nothing to do (third round, 2026-11-12).
     */
    private static function start(ConversationInsight $insight): bool
    {
        $started = ConversationInsight::whereKey($insight->id)->where('status', 'pending')->update(['status' => 'processing']) === 1;

        if ($started) {
            $insight->status = 'processing';
        }

        return $started;
    }

    /**
     * The longest a customer who moved goes without a read from scratch — so
     * the longest a wrong sentence survives with nobody pressing anything
     * (README.md, "One section about the customer").
     *
     * Held by running **daily** and rebuilding what is more than a day short
     * of it ({@see rebuildCandidates()}). A weekly run with a seven-day cutoff
     * could not hold it: the run itself writes the row a few seconds after
     * 03:00, so on the next Sunday at 03:00 that row was seconds short of seven
     * days and every customer it rebuilt waited a second week (roast of
     * 2026-11-12). Any clock edge does that to a cutoff equal to the period.
     */
    public const REBUILD_EVERY_DAYS = 7;

    /**
     * How many rebuilds in a row may fail before the rebuild stops trying
     * that customer. Same number as the sweep's, for the same reason: a
     * conversation the model cannot read would otherwise be paid for every
     * day. A successful read from scratch — a person's "Reler do zero" — starts
     * the count again.
     */
    public const REBUILD_FAILURES_BEFORE_IT_STOPS = self::FAILURES_BEFORE_THE_SWEEP_STOPS;

    /**
     * The customers the daily rebuild should read from scratch:
     *
     * - a finished read on record;
     * - no *successful* read from scratch in the last
     *   `REBUILD_EVERY_DAYS - 1` days — a failed one is not maintenance done
     *   (roast of 2026-11-12), and one in flight is `rereadFromScratch()`'s
     *   to refuse;
     * - fewer than {@see REBUILD_FAILURES_BEFORE_IT_STOPS} failed ones since
     *   the last success;
     * - a message on the seller's line received since the last success, or
     *   none ever. One that did not move is left alone — the same messages
     *   would buy the same summary.
     *
     * By `created_at`, when the message reached us, as the sweep does: an
     * imported message dated last year that arrived today is exactly what a
     * rebuild is for.
     *
     * @return Builder<Customer>
     */
    public static function rebuildCandidates(): Builder
    {
        $cutoff = now()->subDays(self::REBUILD_EVERY_DAYS - 1)->toDateTimeString();

        return Customer::query()
            ->whereHas('latestReadConversationInsight')
            ->whereRaw(<<<'SQL'
                NOT EXISTS (
                    SELECT 1 FROM conversation_insights rebuilt
                    WHERE rebuilt.customer_id = customers.id
                      AND rebuilt.from_scratch
                      AND rebuilt.status = 'done'
                      AND rebuilt.created_at > ?::timestamp
                      AND rebuilt.deleted_at IS NULL
                )
                AND (
                    SELECT count(*) FROM conversation_insights failed
                    WHERE failed.customer_id = customers.id
                      AND failed.from_scratch
                      -- An abandoned run counts as the failure inFlight() will
                      -- turn it into, so the selection and the dry run agree
                      -- with what running it would do (second roast).
                      AND (failed.status = 'failed'
                           OR (failed.status = 'processing' AND failed.updated_at <= ?::timestamp))
                      AND failed.deleted_at IS NULL
                      AND failed.created_at > COALESCE((
                          SELECT max(ok.created_at) FROM conversation_insights ok
                          WHERE ok.customer_id = customers.id
                            AND ok.from_scratch
                            AND ok.status = 'done'
                            AND ok.deleted_at IS NULL
                      ), '-infinity'::timestamp)
                ) < ?
                AND EXISTS (
                    SELECT 1 FROM interactions
                    WHERE interactions.customer_id = customers.id
                      -- The seller's line only (Interaction::scopeOnTheSellersLine()).
                      AND (interactions.type <> 'whatsapp' OR interactions.user_id = customers.assigned_to)
                      AND interactions.created_at > COALESCE((
                          SELECT max(last.created_at) FROM conversation_insights last
                          WHERE last.customer_id = customers.id
                            AND last.from_scratch
                            AND last.status = 'done'
                            AND last.deleted_at IS NULL
                      ), '-infinity'::timestamp)
                )
                SQL, [
                $cutoff,
                now()->subMinutes(self::STUCK_AFTER_MINUTES)->toDateTimeString(),
                self::REBUILD_FAILURES_BEFORE_IT_STOPS,
            ]);
    }

    /** Whether a read is already scheduled or running, which the rebuild leaves alone. */
    public static function readInFlight(Customer $customer): bool
    {
        $existing = static::rowInFlight($customer);

        return $existing !== null && ! static::abandoned($existing);
    }

    /** The row's own word on whether it inherits nothing, or this job's. */
    private function isFresh(ConversationInsight $insight): bool
    {
        return $this->fresh || $insight->from_scratch;
    }

    /**
     * The customers the sweep should look at: a message written over a day ago
     * that no read has covered. Only narrows the field; `dueForSweep()` decides.
     *
     * By `created_at`, the moment we received it, and not `occurred_at`:
     * imported history is dated months back and arrives today.
     *
     * @return Builder<Customer>
     */
    public static function sweepCandidates(): Builder
    {
        return Customer::query()->whereRaw(<<<'SQL'
            EXISTS (
                SELECT 1 FROM interactions
                WHERE interactions.customer_id = customers.id
                  -- The seller's line only (Interaction::scopeOnTheSellersLine()):
                  -- a message on another seller's line is nothing to read here.
                  AND (interactions.type <> 'whatsapp' OR interactions.user_id = customers.assigned_to)
                  AND interactions.created_at <= ?::timestamp
                  AND interactions.id > COALESCE((
                      SELECT (conversation_insights.content->>'covered_through_id')::bigint
                      FROM conversation_insights
                      WHERE conversation_insights.customer_id = customers.id
                        AND conversation_insights.content IS NOT NULL
                      ORDER BY conversation_insights.created_at DESC
                      LIMIT 1
                  ), 0)
            )
            SQL, [now()->subHours(self::STALE_AFTER_HOURS)->toDateTimeString()]);
    }

    /**
     * Whether the sweep may start a read for this customer. Writes nothing, so
     * a dry run can ask it.
     */
    public static function dueForSweep(Customer $customer): bool
    {
        if ($customer->isColleagueThread()) {
            return false;
        }

        $existing = static::rowInFlight($customer);

        if ($existing && ! static::abandoned($existing)) {
            return false;
        }

        $latest = ConversationInsight::where('customer_id', $customer->id)
            ->latest('id')
            ->limit(self::FAILURES_BEFORE_THE_SWEEP_STOPS)
            ->pluck('status');

        // A conversation the model cannot read would otherwise be paid for
        // every hour, forever. A new message still gets its own attempt.
        if ($latest->count() === self::FAILURES_BEFORE_THE_SWEEP_STOPS && $latest->every(fn (string $status) => $status === 'failed')) {
            return false;
        }

        return static::worthReading($customer);
    }

    /**
     * The read already scheduled or running for this customer, if there is one
     * that is still alive.
     */
    private static function inFlight(Customer $customer): ?ConversationInsight
    {
        $existing = static::rowInFlight($customer);

        if ($existing && static::abandoned($existing)) {
            $existing->update(['status' => 'failed']);

            return null;
        }

        return $existing;
    }

    private static function rowInFlight(Customer $customer): ?ConversationInsight
    {
        return ConversationInsight::where('customer_id', $customer->id)
            ->whereIn('status', ['pending', 'processing'])
            ->first();
    }

    private static function abandoned(ConversationInsight $row): bool
    {
        return $row->status === 'processing'
            && $row->updated_at->lessThanOrEqualTo(now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }

    public function handle(ConversationInsightService $service): void
    {
        Tenancy::runFor($this->organizationId, fn () => $this->maybeRun($service));
    }

    private function maybeRun(ConversationInsightService $service): void
    {
        $insight = ConversationInsight::with('customer')->find($this->insightId);

        if (! $insight) {
            // The customer (and its insights, cascade-deleted) went away
            // between the request and the queue.
            return;
        }

        // This job's own first attempt marked the row and then failed, or its
        // previous run ran out of time. Without this the retry returned as
        // "already handled", the job counted as a success, `failed()` never
        // ran, and the row stayed on `processing` with every later read refused.
        if ($insight->status === 'processing' && ($this->continuing || $this->attempts() > 1)) {
            $this->run($service, $insight);

            return;
        }

        // Already handled — by the run this delay was originally scheduled
        // for having already happened via runNow(), or by another instance
        // of this same job. Nothing left to do.
        if ($insight->status !== 'pending') {
            return;
        }

        // A message arrived after this run was scheduled and pushed the
        // quiet window forward (queueFor()'s touch()) — wait out the new
        // window instead of running now. Self-rescheduling, not releasing:
        // this leaves the row 'pending' and does not touch $this->tries.
        // A reset was asked for by a person and is not debounced.
        $quietUntil = $insight->updated_at->addMinutes(self::DEBOUNCE_MINUTES);

        if (! $this->isFresh($insight) && now()->lessThan($quietUntil)) {
            $this->deferUntil($quietUntil);

            return;
        }

        if (! static::start($insight)) {
            return;
        }

        $this->run($service, $insight);
    }

    /**
     * Puts this run back on the queue for when the conversation has settled.
     *
     * **A connection with no concept of a delay must not be handed one.**
     * `sync` runs a "delayed" job immediately, inside the dispatch — which
     * re-enters `maybeRun()`, finds the same unexpired window, and dispatches
     * again, forever. It is not a slow failure: it is a stack overflow a
     * quarter of a million frames deep, reported as `Premature end of PHP
     * process` with nothing naming this method.
     *
     * Nothing in the application reaches it — production is `redis` and every
     * test that calls `queueFor()` fakes the queue first — which is exactly
     * what makes it worth a guard rather than a comment: it is armed for
     * whoever writes the next test without the fake, and the crash says
     * nothing about where it came from.
     *
     * Skipping the dispatch loses nothing. The row stays `pending`, which is
     * the same state the delay was going to leave it in, and `queueFor()`
     * treats a pending row as a run already scheduled — so the next message
     * `touch()`es it forward and the read happens when the conversation
     * actually settles, which is all the deferral ever meant.
     *
     * **The check is on the resolved connection, not on `config('queue.default')`.**
     * Under `Queue::fake()` the config still says `sync` while the dispatch is
     * recorded rather than run — perfectly safe, and the thing a test asserting
     * the deferral is asserting. Reading the config name would skip it there
     * too, and the test would fail for a reason that has nothing to do with the
     * bug this guards.
     */
    private function deferUntil(CarbonInterface $quietUntil): void
    {
        if ($this->wouldRunInline()) {
            return;
        }

        static::dispatch($this->organizationId, $this->insightId)->delay($quietUntil);
    }

    /**
     * Whether a delayed dispatch of this job would execute right here, inside
     * the dispatch, instead of waiting.
     *
     * **A partial fake is the case the plain check misses.** `Queue::fake([X::class])`
     * answers `connection()` with itself, so it does not look like `sync` — but
     * it hands every job it does not record straight to the real connection,
     * and on `sync` that runs it. A test faking only some other job then loops
     * here exactly as an unfaked one would, and only on the runs where the
     * clock makes `worthReading()` true after a read, so it looks like a flake.
     */
    private function wouldRunInline(): bool
    {
        $queue = Queue::getFacadeRoot();

        if ($queue instanceof QueueFake) {
            return ! $queue->shouldFakeJob($this)
                && config('queue.connections.'.config('queue.default').'.driver') === 'sync';
        }

        return Queue::connection() instanceof SyncQueue;
    }

    private function run(ConversationInsightService $service, ConversationInsight $insight): void
    {
        // A rebuild nobody asked for stops when the unasked-read budget is
        // gone, before each chunk it would buy — checking only when the batch
        // was queued let a night of continuations spend past the ceiling, and
        // checking once per job let a job buy its remaining chunks (both
        // roasts of 2026-11-12). So a budgeted row reads one chunk per job,
        // below, and every job asks first.
        if ($insight->budgeted && UnaskedReadBudget::reached() && $this->cancelForTheBudget($insight)) {
            return;
        }

        $fresh = $this->isFresh($insight);

        $insight->update(['status' => 'processing']);

        // Its own progress first: a retry or a continuation picks up where the
        // last chunk was saved instead of paying for the whole history again.
        // A fresh read inherits no other row's summary, only its own progress.
        $previous = match (true) {
            $insight->content !== null => $insight,
            $fresh => null,
            default => ConversationInsight::where('customer_id', $insight->customer_id)
                ->where('id', '!=', $insight->id)
                ->whereNotNull('content')
                ->latest('created_at')
                ->first(),
        };

        $content = $service->generate(
            $insight->customer,
            $previous,
            fn (array $progress) => $insight->update(['content' => $progress]),
            // One chunk, then yield, for a read the budget can stop.
            $insight->budgeted ? now() : now()->addSeconds(self::WORK_SECONDS),
        );

        if (isset($content['walk'])) {
            $next = new static($this->organizationId, $this->insightId);
            $next->continuing = true;
            $next->fresh = $fresh;

            dispatch($next);

            return;
        }

        // Null means nothing new to summarize (no interactions at all, or
        // none since the previous run) — a no-op, not a failure. Keep
        // whatever content already existed so the panel does not go blank.
        $insight->update([
            'content' => $content ?? $previous?->content,
            'status' => 'done',
        ]);

        // What arrived while this was reading could not queue anything, since
        // the row was `processing`. If it is worth a read, this is its turn.
        static::queueFor($insight->customer);
    }

    /**
     * Cancels the rebuild's row for the budget, and says whether it did.
     *
     * **Conditional on the row still being budgeted.** A person's "Reler do
     * zero" can take the row over between this job loading it and getting
     * here; the delete then matches nothing, and the read goes ahead for the
     * person (second roast, 2026-11-12).
     *
     * **What arrived during the rebuild gets its own turn.** A message landing
     * while the row was in flight could queue nothing, so cancelling would
     * strand it; it is handed to `queueFor()`, as a finished read hands it.
     * Only what arrived *after this rebuild began*: messages already waiting
     * before it are the hourly sweep's, under the same ceiling, and handing
     * them off here would turn a cancelled rebuild into an uncapped read.
     */
    private function cancelForTheBudget(ConversationInsight $insight): bool
    {
        $cancelled = ConversationInsight::whereKey($insight->id)->where('budgeted', true)->delete() === 1;

        if (! $cancelled) {
            $insight->refresh();

            return false;
        }

        Log::warning('Conversation read rebuild stopped: the monthly ceiling was reached.', [
            'organization_id' => $this->organizationId,
            'insight_id' => $insight->id,
        ]);

        $customer = $insight->customer;
        // `>=`: timestamps here keep whole seconds, and a message landing in
        // the rebuild's own second would otherwise be neither before it nor
        // after it. One that came a moment *before*, in that second, is handed
        // off with it, which costs nothing (third round, 2026-11-12).
        $arrivedSince = $customer->interactions()->onTheSellersLine($customer)->where('created_at', '>=', $insight->created_at)->exists();

        if ($arrivedSince) {
            static::queueFor($customer);
        }

        return true;
    }

    public function failed(Throwable $exception): void
    {
        Tenancy::runFor(
            $this->organizationId,
            fn () => ConversationInsight::where('id', $this->insightId)->update(['status' => 'failed']),
        );
    }
}
