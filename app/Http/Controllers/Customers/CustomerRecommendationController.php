<?php

namespace App\Http\Controllers\Customers;

use App\Actions\FollowUp\RecordWait;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Customers\RecommendationService;
use App\View\Components\Customers\Recommendation;

class CustomerRecommendationController extends Controller
{
    /**
     * Works out what to do about this customer, now.
     *
     * **A POST for a read**, and deliberately so: this spends a model call, and
     * a GET that costs money is one any other page can fire — an `<img src>` in
     * the browser of whoever is signed in, as often as it likes.
     *
     * `sell` and not `update`: this writes nothing. A recommendation is a
     * reading of rows the caller may already see, and a colleague thread is
     * nobody to sell to.
     *
     * Answered inline rather than queued and polled, because the output is
     * eight short fields rather than a document — see
     * `RecommendationService::read()`.
     *
     * `refresh: false` is what keeps that true. The dossier's default is to
     * bring the conversation summary up to date first, which is a second model
     * call — inline, ahead of this one, and only when the conversation actually
     * moved, which is exactly when somebody presses this button. Two chained
     * calls is a browser request that can outlast the browser. The summary is
     * re-read on the queue instead and lands for next time.
     *
     * A reading that says "esperar" is also the home's answer about this
     * customer ({@see RecordWait}): without that row the home would ask again
     * as soon as the cache let go, and pay again to hear the same thing.
     */
    public function store(Customer $customer, RecommendationService $recommendations, RecordWait $recordWait)
    {
        $this->authorize('sell', $customer);

        $reading = $recommendations->for($customer, refresh: false);

        $recordWait->handle($customer, $reading);

        return response()->json([
            'updatableSlots' => [
                (new Recommendation($customer, $reading))->toSlot(),
            ],
        ]);
    }
}
