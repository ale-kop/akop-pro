<?php

namespace App\Actions\FollowUp;

use App\Enums\FollowUpAction;
use App\Enums\RecommendationVerdict;
use App\Models\Customer;
use App\Models\FollowUpAnswer;
use App\Services\FollowUpQueue;
use App\Support\Assistant\Moment;
use App\Support\Customers\Recommendation;
use App\Support\FollowUp\Reason;
use Illuminate\Support\Carbon;

/**
 * Writes down a reading that said "esperar" — or "com o cliente" — as an
 * answer to the home's question about that customer.
 *
 * The cached reading lasts half an hour, and the home used to treat it as the
 * answer: the customer came back as a card when it expired, and "Escrever a
 * mensagem" paid again for the same "esperar". Kept as a row, it quiets the
 * customer on the queue's own clock, and the report counts it apart from what
 * anybody pressed.
 *
 * - **Only where somebody paid for the reading** — the home's "Escrever a
 *   mensagem" and the customer screen's "Avaliar", both POSTs. Never on a page
 *   load: the home does not write by being opened.
 * - **For the customer's own seller**, whoever pressed: it is their queue that
 *   the reading answers. A customer nobody is assigned to has no queue, and
 *   one with nothing cold on it has no question — nothing is written for
 *   either.
 * - **For as long as the reading said**, when it named a day ("até sexta"),
 *   held between one and fourteen days; three otherwise.
 * - **Once.** A second "Avaliar" on the same "esperar" finds the first row.
 */
class RecordWait
{
    private const MIN_DAYS = 1;

    private const MAX_DAYS = 14;

    public function __construct(
        private readonly FollowUpQueue $queue,
    ) {}

    public function handle(Customer $customer, ?Recommendation $reading): ?FollowUpAnswer
    {
        if (! in_array($reading?->verdict, [RecommendationVerdict::Wait, RecommendationVerdict::TheirMove], true)) {
            return null;
        }

        $seller = $customer->assignedTo;

        if (! $seller) {
            return null;
        }

        $already = FollowUpAnswer::query()
            ->quieting()
            ->where('customer_id', $customer->getKey())
            ->where('user_id', $seller->getKey())
            ->where('action', FollowUpAction::Wait)
            ->first();

        if ($already) {
            return $already;
        }

        $reasons = $this->queue->reasonsFor($seller, $customer);
        $primary = $reasons->first();

        if (! $primary) {
            return null;
        }

        return FollowUpAnswer::create([
            'customer_id' => $customer->getKey(),
            'user_id' => $seller->getKey(),
            'signal' => $primary->signal,
            'subject_id' => $primary->subject->getKey(),
            'reasons' => $reasons->map(fn (Reason $each) => $each->key())->values()->all(),
            'action' => FollowUpAction::Wait,
            'quiet_until' => $this->until($reading->until),
        ]);
    }

    private function until(?string $phrase): Carbon
    {
        [$day] = filled($phrase) ? Moment::parse($phrase) : [null];

        if (! $day) {
            return FollowUpAction::Wait->quietUntil();
        }

        $earliest = now()->addDays(self::MIN_DAYS)->startOfDay();
        $latest = now()->addDays(self::MAX_DAYS)->startOfDay();

        return $day->lt($earliest) ? $earliest : ($day->gt($latest) ? $latest : $day);
    }
}
