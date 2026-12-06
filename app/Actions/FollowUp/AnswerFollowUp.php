<?php

namespace App\Actions\FollowUp;

use App\Enums\DealStatus;
use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use App\Exceptions\FollowUpQuestionChanged;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\FollowUpAnswer;
use App\Models\User;
use App\Services\FollowUpQueue;
use App\Support\FollowUp\Reason;
use Illuminate\Support\Facades\DB;

/**
 * Carries out one answer to a question on the home, and writes down that it
 * was given.
 *
 * **The question is asked again first**, through the queue's own definition
 * ({@see FollowUpQueue::reasonsFor()}), with the subject locked. Between the
 * page being drawn and the button being pressed the task may have been
 * completed, the deal won, the customer handed to a colleague — and an answer
 * applied over that is a change nobody meant. Nothing that no longer holds is
 * answered ({@see FollowUpQuestionChanged}).
 *
 * Both halves in one transaction: an answer recorded over a change that did
 * not happen would quiet the customer for nothing, and a change with no answer
 * behind it would be invisible to whoever is measuring the questions.
 *
 * What the change replaced goes into `undo`, so {@see UndoFollowUpAnswer} puts
 * back exactly that rather than reconstructing it. Which reasons were on the
 * card goes into `reasons`, which is exactly what the answer quiets.
 */
class AnswerFollowUp
{
    public function __construct(
        private readonly FollowUpQueue $queue,
    ) {}

    public function handle(
        User $user,
        Customer $customer,
        FollowUpSignal $signal,
        int $subjectId,
        FollowUpAction $action,
    ): FollowUpAnswer {
        return DB::transaction(function () use ($user, $customer, $signal, $subjectId, $action) {
            // Held until the answer is written, so a second press — another tab,
            // a colleague's screen — waits and then reads what this one left.
            ($signal->aboutADeal() ? Deal::query() : AgendaEntry::query())
                ->whereKey($subjectId)
                ->lockForUpdate()
                ->first();

            $reasons = $this->queue->reasonsFor($user, $customer);
            $reason = $reasons->first(fn (Reason $each) => $each->signal === $signal && $each->subject->getKey() === $subjectId);

            if (! $reason) {
                throw new FollowUpQuestionChanged($user);
            }

            $undo = $this->apply($reason->subject, $action);

            return FollowUpAnswer::create([
                'customer_id' => $customer->getKey(),
                'user_id' => $user->getKey(),
                'signal' => $signal,
                'subject_id' => $subjectId,
                'reasons' => $reasons->map(fn (Reason $each) => $each->key())->values()->all(),
                'action' => $action,
                'quiet_until' => $action->quietUntil(),
                'undo' => $undo,
            ]);
        });
    }

    /**
     * @return ?array<string, mixed> what the change replaced; null when the
     *                               answer changed nothing on record
     */
    private function apply(Deal|AgendaEntry $subject, FollowUpAction $action): ?array
    {
        return match ($action) {
            FollowUpAction::Complete => $this->complete($subject),
            FollowUpAction::RescheduleToday => $this->reschedule($subject, today()),
            FollowUpAction::RescheduleTomorrow => $this->reschedule($subject, today()->addDay()),
            FollowUpAction::MarkLost => $this->markLost($subject),
            default => null,
        };
    }

    private function complete(AgendaEntry $entry): array
    {
        $entry->update(['done' => true]);

        return ['done' => false];
    }

    private function reschedule(AgendaEntry $entry, $day): array
    {
        $before = $entry->due_date->toDateString();

        $entry->update(['due_date' => $day]);

        return ['due_date' => $before];
    }

    private function markLost(Deal $deal): array
    {
        $before = [
            'stage_id' => $deal->stage_id,
            'stage_entered_at' => $deal->stage_entered_at?->toDateTimeString(),
        ];

        $deal->moveTo(DealStage::requireFor(DealStatus::Lost));

        return $before;
    }
}
