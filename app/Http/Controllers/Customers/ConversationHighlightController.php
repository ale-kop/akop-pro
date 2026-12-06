<?php

namespace App\Http\Controllers\Customers;

use App\Http\Controllers\Controller;
use App\Models\ConversationHighlight;
use App\Models\Customer;
use App\View\Components\Customers\Highlights;

class ConversationHighlightController extends Controller
{
    /**
     * "Não é isso": a salesperson disagreeing with what the scan read.
     *
     * A soft delete, for the reason agenda entries are soft-deleted: the
     * disagreement is the only measure of whether these are right, and the row
     * left behind is what stops the next pass from writing the same thing again
     * out of the same message.
     */
    public function destroy(Customer $customer, ConversationHighlight $conversationHighlight)
    {
        $this->authorize('sell', $customer);

        $conversationHighlight->forceFill(['deleted_by' => auth()->id()])->save();
        $conversationHighlight->delete();

        return response()->json([
            'updatableSlots' => [Highlights::slot($customer)],
            'message' => 'Destaque removido. Não volto a mostrar este.',
        ]);
    }
}
