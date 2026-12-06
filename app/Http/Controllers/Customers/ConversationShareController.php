<?php

namespace App\Http\Controllers\Customers;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConversationShares\PreviewConversationShareRequest;
use App\Http\Requests\ConversationShares\StoreConversationShareRequest;
use App\Models\ConversationShare;
use App\Models\Customer;
use App\Services\Customers\ConversationSharing;
use App\View\Components\Customers\ConversationShareLinks;
use App\View\Components\Customers\ConversationSharePreview;
use Illuminate\Support\Carbon;

/**
 * A line's owner sharing a selection of their messages with one customer — the
 * one way somebody else reads a message's words (README, "A message's words
 * are its line owner's").
 *
 * Every action is the owner's own: `CustomerPolicy::share` asks whether the
 * signed-in person owns WhatsApp rows here, and a role, an assignment or a
 * support visit makes nobody an owner.
 */
class ConversationShareController extends Controller
{
    /** `#main-modal`'s content. */
    public function create(Customer $customer)
    {
        $this->authorize('share', $customer);

        return response()->json([
            'content' => view('customers.partials.conversation-share', ['customer' => $customer])->render(),
        ]);
    }

    public function preview(PreviewConversationShareRequest $request, Customer $customer, ConversationSharing $sharing)
    {
        $this->authorize('share', $customer);

        $rows = $sharing->shareable(
            $request->user(),
            $customer,
            Carbon::parse($request->validated('from')),
            Carbon::parse($request->validated('until')),
        );

        return response()->json([
            'updatableSlots' => [ConversationSharePreview::slot($customer, $rows)],
        ]);
    }

    /**
     * The URL goes out in this response and nowhere else: only the token's hash
     * is kept. The preview is cleared with it, so a second click cannot issue a
     * second link for the same selection by accident.
     */
    public function store(StoreConversationShareRequest $request, Customer $customer, ConversationSharing $sharing)
    {
        $this->authorize('share', $customer);

        $url = $sharing->issue($request->user(), $customer, $request->validated('items'));

        return response()->json([
            'message' => 'Link criado.',
            'updatableSlots' => [
                ConversationSharePreview::slot($customer),
                ConversationShareLinks::slot($customer, $url),
            ],
        ]);
    }

    /**
     * Stops the next request. It recalls nothing already read or copied, and
     * the sentence shown when the link was issued says so.
     */
    public function destroy(Customer $customer, ConversationShare $conversationShare)
    {
        $this->authorize('delete', $conversationShare);

        $conversationShare->update(['revoked_at' => now()]);

        return response()->json([
            'message' => 'Link revogado.',
            'updatableSlots' => [ConversationShareLinks::slot($customer)],
        ]);
    }
}
