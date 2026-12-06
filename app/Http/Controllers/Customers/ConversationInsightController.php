<?php

namespace App\Http\Controllers\Customers;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\Customer;
use App\View\Components\Customers\ConversationInsight;

/**
 * "Quem é o cliente" — the conversation read, drawn as the one section about
 * the person (docs-and-specs/customer-ficha-phase-2.md).
 */
class ConversationInsightController extends Controller
{
    /**
     * "Reler do zero": a read that inherits nothing from the summary on
     * record and walks the whole history again.
     *
     * The rolling read treats its previous summary as ground truth and never
     * contradicts it, so a wrong sentence, once written, is carried forward on
     * every later read. This is the seller's lever against that — a reset,
     * not a per-claim correction.
     *
     * A read already on its way is the answer to a second press, and it is
     * answered with the slot rather than a 409: from the screen's point of
     * view nothing went wrong, and the pending state is what `poll-slot.js`
     * is waiting to be handed either way.
     */
    public function store(Customer $customer)
    {
        $this->authorize('sell', $customer);

        AnalyzeConversationHistory::rereadFromScratch($customer);

        return response()->json([
            'updatableSlots' => [ConversationInsight::slot($customer->refresh())],
        ]);
    }

    /**
     * Polled by poll-slot.js while the latest insight is pending/processing.
     * The automatic reads are queued as new WhatsApp interactions land (see
     * RecordWhatsAppEvent and AnalyzeConversationHistory::queueFor), never by
     * a click on this page; the one click here is the reset above.
     */
    public function show(Customer $customer)
    {
        $this->authorize('sell', $customer);

        return response()->json([
            'updatableSlots' => [ConversationInsight::slot($customer)],
        ]);
    }
}
