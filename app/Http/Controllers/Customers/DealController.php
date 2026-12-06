<?php

namespace App\Http\Controllers\Customers;

use App\Enums\DealStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDealRequest;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\View\Components\Customers\Deals;

class DealController extends Controller
{
    public function store(StoreDealRequest $request, Customer $customer)
    {
        $this->authorize('sell', $customer);

        Deal::start($customer, [
            'user_id' => auth()->id(),
            'title' => $request->validated('title'),
            'opened_at' => now(),
        ]);

        return response()->json([
            'updatableSlots' => [Deals::slot($customer)],
            'message' => 'Negócio criado.',
        ]);
    }

    public function markWon(Customer $customer, Deal $deal)
    {
        $this->authorize('sell', $customer);

        $deal->moveTo(DealStage::requireFor(DealStatus::Won));

        return response()->json([
            'updatableSlots' => [Deals::slot($customer)],
            'message' => 'Negócio marcado como ganho.',
        ]);
    }

    public function markLost(Customer $customer, Deal $deal)
    {
        $this->authorize('sell', $customer);

        $deal->moveTo(DealStage::requireFor(DealStatus::Lost));

        return response()->json([
            'updatableSlots' => [Deals::slot($customer)],
            'message' => 'Negócio marcado como perdido.',
        ]);
    }

    public function destroy(Customer $customer, Deal $deal)
    {
        $this->authorize('sell', $customer);

        $deal->delete();

        return response()->json([
            'updatableSlots' => [Deals::slot($customer)],
            'message' => 'Negócio apagado.',
        ]);
    }
}
