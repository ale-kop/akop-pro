<?php

namespace App\Jobs;

use App\Actions\Agenda\RecordPendingRequests;
use App\Actions\Conversation\RecordConversationHighlights;
use App\Enums\AgendaEntryKind;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Services\FollowUpQueue;
use App\Services\PendingRequestService;
use App\Support\Conversation\ConversationReading;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One customer's "Destaques", read once for a conversation the scan will not
 * read again.
 *
 * The scan reads a conversation only when it moves, and only its last week
 * ({@see RecordPendingRequests::HORIZON_DAYS}). So at the
 * deploy that brought highlights in, every customer started with none, and the
 * stalled ones — the ones the home asks about — would have stayed that way
 * until they wrote again. This is that first reading, dispatched by the
 * migration `backfill_conversation_highlights`, and nothing else ever
 * dispatches it.
 *
 * - **The scan's whole prompt, every other answer thrown away.** One prompt to
 *   keep right instead of a second, highlights-only variant drifting from it.
 *   The tasks, promises and deal it also finds are never written: those
 *   conversations were already read for them, and writing them now would ask
 *   the duplicate guards to do something they were not built for. No watermark
 *   moves. Metered under `PendingRequest`, which `read()` already does.
 * - **Its own window**: the last fifteen messages within
 *   {@see ConversationHighlight::CEILING_DAYS} — the scan's week reads nothing
 *   for a customer who went quiet.
 * - **Paid once per customer.** Skipped when the customer already has any
 *   highlight row (the live scan got there first, or a run before this one
 *   did), and when another job for the same customer holds the marker — a
 *   migration that failed after dispatching and ran again on the next deploy
 *   dispatches its jobs a second time.
 */
class BackfillConversationHighlights implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    /** The most the migration dispatches; past it, the rest are named in the log. */
    public const CAP = 200;

    /**
     * How far apart the jobs are dispatched. The `default` lane is one process
     * and the assistant's replies run on it, so live work is never behind more
     * than one of these.
     */
    public const SPACING_SECONDS = 90;

    /** Same as `DetectPendingRequests`: one 60s model call and the queries around it. */
    public int $timeout = 120;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $customerId,
    ) {}

    /**
     * Who is worth a first reading, inside the tenant already entered: a
     * customer (never a colleague thread — the customer scope), not written
     * off, with nothing highlighted yet, who wrote within the window, and whom
     * the home could ask about — an open deal, a promise not kept, a task not
     * done. Most recently active first, so a cap cuts the coldest.
     *
     * @return Builder<Customer>
     */
    public static function candidates(): Builder
    {
        $since = now()->subDays(ConversationHighlight::CEILING_DAYS);

        return Customer::query()
            ->whereNot(fn (Builder $customer) => $customer->writtenOff())
            ->whereDoesntHave('conversationHighlights', fn (Builder $any) => $any->withTrashed())
            ->whereHas('interactions', fn (Builder $said) => $said
                ->onItsSellersLine()
                ->where('metadata->direction', 'in')
                ->where('occurred_at', '>=', $since))
            ->where(fn (Builder $askable) => $askable
                ->whereHas('deals', fn (Builder $deal) => $deal->open())
                ->orWhereHas('agendaEntries', fn (Builder $entry) => $entry
                    ->whereIn('kind', [AgendaEntryKind::Promise, AgendaEntryKind::Task])
                    ->where('done', false)
                    ->notADuplicate()
                    ->where(fn (Builder $due) => $due
                        ->where('kind', AgendaEntryKind::Promise)
                        ->orWhereDate('due_date', '>=', today()->subDays(FollowUpQueue::OVERDUE_HORIZON_DAYS)))))
            ->orderByDesc(Interaction::query()
                ->select('occurred_at')
                ->whereColumn('interactions.customer_id', 'customers.id')
                ->latest('occurred_at')
                ->limit(1));
    }

    public function handle(PendingRequestService $service, RecordConversationHighlights $record): void
    {
        Tenancy::runFor($this->organizationId, function () use ($service, $record) {
            // The prompt names the salesperson; a single `find()` would
            // lazy-load it in silence (AGENTS.md, "Strict mode").
            $customer = Customer::with('assignedTo:id,name')->find($this->customerId);

            if (! $customer || $customer->conversationHighlights()->withTrashed()->exists() || ! $this->claim()) {
                return;
            }

            $window = Interaction::query()
                ->where('customer_id', $customer->getKey())
                ->onTheSellersLine($customer)
                ->where('occurred_at', '>=', now()->subDays(ConversationHighlight::CEILING_DAYS))
                ->select(['id', 'occurred_at', 'type', 'content', 'metadata'])
                ->latest('occurred_at')
                ->limit(PendingRequestService::MESSAGES_READ)
                ->get()
                ->reverse()
                ->values();

            if (! $window->contains(fn (Interaction $message) => $message->inbound())) {
                return;
            }

            $reading = $service->read($customer, $window, collect(), collect());

            $record->handle($customer, new ConversationReading(highlights: $reading->highlights));
        });
    }

    /**
     * One job per customer pays: the first to take the marker. A retry of
     * that same job is the same owner and goes on.
     */
    private function claim(): bool
    {
        $key = "highlights-backfill:{$this->organizationId}:{$this->customerId}";
        $owner = $this->job?->uuid() ?? (string) Str::uuid();

        return Cache::add($key, $owner, now()->addDay()) || Cache::get($key) === $owner;
    }
}
