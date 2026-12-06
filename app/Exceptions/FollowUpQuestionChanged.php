<?php

namespace App\Exceptions;

use App\Models\User;
use App\View\Components\Profile\FollowUps;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An answer arrived for a question the record no longer asks: the task was
 * completed elsewhere, a colleague moved the deal, the day was changed by hand.
 *
 * Refused rather than applied, because applying it is the damage — "Não
 * fechou" on a deal won in the meantime turns the win into a loss, and "Já
 * fiz" on a task somebody else ticked leaves an undo that would un-tick their
 * work. The answer goes back as the queue redrawn, so the seller sees what
 * changed instead of an error.
 *
 * Not reported: two tabs and a slow phone produce it on an ordinary day.
 */
class FollowUpQuestionChanged extends RuntimeException
{
    public function __construct(public readonly User $user)
    {
        parent::__construct('The follow-up question no longer holds.');
    }

    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => 'Isso já mudou — atualizei a lista.',
            'type' => 'warning',
            'updatableSlots' => [FollowUps::slot($this->user)],
        ]);
    }
}
