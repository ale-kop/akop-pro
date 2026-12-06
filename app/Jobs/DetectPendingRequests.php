<?php

namespace App\Jobs;

use App\Actions\Agenda\RecordPendingRequests;
use App\Models\Customer;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One customer's conversation, read for a request nobody answered.
 *
 * A job and not work done inside `ScanPendingRequests` itself: this makes a
 * model call, and a sweep that did fifty of them in series would hold the
 * scheduler for minutes and lose everything it had found if the fifty-first
 * timed out.
 *
 * Same tenancy shape as `AnalyzeConversationHistory`: the worker has no
 * request, so `customers`, `interactions` and `agenda_entries` — all under RLS —
 * are unreachable without entering the tenant explicitly first. The organization
 * travels in the payload rather than being read off the customer, because
 * reading it off the customer is the query the policy is already refusing.
 */
class DetectPendingRequests implements ShouldQueue
{
    use Queueable;

    /**
     * The service allows the model 60s. This leaves room for the queries around
     * it and stays well under `retry_after` (300) and the queue lane's
     * `stopwaitsecs` (260) — see "A new job's `$timeout`" in AGENTS.md.
     */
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

    public function handle(RecordPendingRequests $record): void
    {
        Tenancy::runFor($this->organizationId, function () use ($record) {
            // Explicit eager load, not decoration: `Model::preventLazyLoading()`
            // is only armed when more than one row is hydrated, so a `find()`
            // lazy-loads in silence — and the prompt names the salesperson.
            // Past the customer scope: the sweep picks colleague threads too.
            $customer = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->with('assignedTo:id,name')->find($this->customerId);

            // Deleted between the sweep and the queue. There is nothing to read
            // and nobody to tell.
            if ($customer) {
                $record->handle($customer);
            }
        });
    }

    /**
     * A conversation this cannot read is marked as read anyway.
     *
     * That is deliberate and it is the opposite of what the other jobs here do,
     * so it is worth stating why. The sweep runs every ten minutes and picks
     * candidates by "has unread inbound messages" — so a conversation that makes
     * the model answer in prose is not retried three times, it is retried three
     * times *every ten minutes, forever*, on AKOP's own bill, for the same answer.
     *
     * Moving the watermark costs at most the requests inside one window, and the
     * exception is reported either way, so somebody knows a conversation was
     * skipped. Leaving it costs a permanent, silent, recurring charge that looks
     * like ordinary usage on the invoice.
     */
    public function failed(Throwable $exception): void
    {
        Tenancy::runFor($this->organizationId, function () {
            $customer = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->with('latestInteraction')->find($this->customerId);

            $latest = $customer?->latestInteraction?->occurred_at;

            if ($latest) {
                $customer->update(['pending_requests_covered_until' => $latest]);
            }
        });
    }
}
