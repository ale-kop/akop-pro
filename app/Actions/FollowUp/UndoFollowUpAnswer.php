<?php

namespace App\Actions\FollowUp;

use App\Enums\FollowUpAction;
use App\Models\AgendaEntry;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\FollowUpAnswer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Desfazer": takes an answer back.
 *
 * A one-tap answer is only safe when it can be taken back, and that is what
 * lets the home skip a confirmation dialog on "Não fechou — encerrar".
 *
 * **The row stays, stamped `undone_at`.** It stops quieting the customer, and
 * whoever measures the questions can still see that this one was answered and
 * then taken back — a misclick is information about the buttons.
 *
 * **Only what the answer changed is put back, and only if it still reads the
 * way the answer left it.** A task somebody has rescheduled again since, or a
 * deal somebody moved by hand, belongs to that later decision; undoing over it
 * would erase a change nobody here made — and the seller is told so, rather
 * than shown "Desfazer" working when it did nothing.
 */
class UndoFollowUpAnswer
{
    /**
     * @return bool false when the answer had changed something and that thing
     *              has changed again since, so it was left as it is
     */
    public function handle(FollowUpAnswer $answer): bool
    {
        if ($answer->undone_at) {
            return true;
        }

        return DB::transaction(function () use ($answer) {
            $reverted = $this->revert($answer);

            $answer->forceFill(['undone_at' => now()])->save();

            return $reverted;
        });
    }

    private function revert(FollowUpAnswer $answer): bool
    {
        $before = $answer->undo ?? [];

        if ($answer->action === FollowUpAction::MarkLost) {
            $deal = Deal::find($answer->subject_id);
            $stage = DealStage::find($before['stage_id'] ?? null);

            if (! $deal || ! $stage || ! $this->untouched($deal, $answer)) {
                return false;
            }

            $deal->returnTo($stage, Carbon::parse($before['stage_entered_at']));

            return true;
        }

        if ($before === []) {
            return true;
        }

        $entry = AgendaEntry::find($answer->subject_id);

        if (! $entry || ! $this->untouched($entry, $answer)) {
            return false;
        }

        $entry->update($before);

        return true;
    }

    private function untouched(Deal|AgendaEntry $subject, FollowUpAnswer $answer): bool
    {
        return $subject->updated_at->lte($answer->created_at->copy()->addSecond());
    }
}
