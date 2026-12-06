<?php

namespace App\Http\Controllers;

use App\Actions\FollowUp\AnswerFollowUp;
use App\Actions\FollowUp\RecordWait;
use App\Actions\FollowUp\UndoFollowUpAnswer;
use App\Enums\FollowUpAction;
use App\Http\Requests\FollowUp\AnswerFollowUpRequest;
use App\Models\Customer;
use App\Models\FollowUpAnswer;
use App\Services\Customers\RecommendationService;
use App\View\Components\Profile\FollowUps;

/**
 * The answers to "Para decidir hoje", on the home. Each response is the queue
 * redrawn, so the answered card is gone and the one after it is on top.
 */
class FollowUpController extends Controller
{
    /**
     * The subject is found through the queue's own reasons for this customer
     * ({@see AnswerFollowUp}), so an id from somewhere else, or a question the
     * record no longer asks, is refused rather than answered about the wrong
     * thing.
     */
    public function store(AnswerFollowUpRequest $request, Customer $customer, FollowUpAction $action, AnswerFollowUp $answerFollowUp)
    {
        $this->authorize('sell', $customer);
        $this->authorize('create', [FollowUpAnswer::class, $customer]);

        $answer = $answerFollowUp->handle(
            $request->user(),
            $customer,
            $request->signal(),
            (int) $request->validated('subject_id'),
            $action,
        );

        return response()->json([
            'updatableSlots' => [
                FollowUps::slot($request->user(), focus: $request->integer('next') ?: null, undo: $answer),
            ],
        ]);
    }

    /**
     * "Desfazer". The customer comes back to the top of the pile, since that
     * is the question somebody just said they did not mean to answer.
     */
    public function destroy(FollowUpAnswer $followUpAnswer, UndoFollowUpAnswer $undo)
    {
        $this->authorize('delete', $followUpAnswer);

        $reverted = $undo->handle($followUpAnswer);

        return response()->json([
            'updatableSlots' => [FollowUps::slot(request()->user(), focus: $followUpAnswer->customer_id)],
            ...($reverted ? [] : [
                'message' => 'Não desfiz a alteração: ela mudou depois da sua resposta. A pergunta voltou para a lista.',
                'type' => 'warning',
            ]),
        ]);
    }

    /**
     * "Escrever a mensagem": the recommendation, asked for from the card.
     *
     * The same reading the customer screen's "Avaliar" asks for, under the same
     * per-user allowance, and the same consent — a press, never a page load.
     * `refresh: false` for the reason `CustomerRecommendationController` gives:
     * a second model call inline would outlast the browser.
     *
     * Its verdict decides where the card goes. "Agir" fills in the message;
     * "esperar" and "com o cliente" are recorded as an answer ({@see RecordWait})
     * that takes the customer off the queue and names them under it, because
     * the home looked and the right move is none.
     */
    public function message(Customer $customer, RecommendationService $recommendations, RecordWait $recordWait)
    {
        $this->authorize('sell', $customer);

        $reading = $recommendations->cached($customer);

        if (! $reading) {
            if (! $recommendations->claim($customer)) {
                return response()->json([
                    'message' => 'Já estou escrevendo essa mensagem. Em instantes ela aparece aqui.',
                    'type' => 'info',
                ]);
            }

            try {
                $reading = $recommendations->for($customer, refresh: false);
            } finally {
                $recommendations->release($customer);
            }
        }

        $recordWait->handle($customer, $reading);

        return response()->json([
            'updatableSlots' => [FollowUps::slot(request()->user(), focus: $customer->getKey())],
        ]);
    }
}
