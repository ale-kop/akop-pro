<?php

namespace App\Http\Controllers\Customers;

use App\Actions\Customers\LogInteraction;
use App\Enums\InteractionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreInteractionRequest;
use App\Models\Customer;
use App\Models\Interaction;
use App\View\Components\Customers\Timeline;

/**
 * What happened away from WhatsApp — a call, a meeting, something worth
 * remembering — put into the customer's history by hand.
 *
 * Until this existed the only writers of `interactions` were the WhatsApp
 * webhook and our own outbound sender, so six of the seven `InteractionType`
 * cases were unreachable and a salesperson who works the phone had no way to
 * record any of it. That also made them permanently "parado": every staleness
 * read in the app goes through `Customer::latestInteraction()`, which only
 * WhatsApp traffic could move.
 *
 * The write goes through `LogInteraction` and the delete stays inline, and the
 * split is the project's own rule rather than an inconsistency: a bare
 * `delete()` with no further steps belongs in the controller, while the write
 * picks the open context and stamps the source — two decisions, shared with the
 * assistant's `registro` command, that had already drifted apart once when they
 * were two copies.
 */
class InteractionController extends Controller
{
    public function __construct(
        private readonly LogInteraction $log,
    ) {}

    public function store(StoreInteractionRequest $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $this->log->handle(
            $customer,
            $request->user(),
            $request->enum('type', InteractionType::class),
            $request->validated('content'),
            Interaction::SOURCE_MANUAL,
        );

        return response()->json([
            'updatableSlots' => [Timeline::slot($customer)],
            'message' => 'Registro salvo.',
        ]);
    }

    /**
     * Only what a person put here.
     *
     * A message the webhook recorded is a record of what was actually said, and
     * deleting one would leave the history disagreeing with the conversation it
     * came from — silently, since nothing else in the app would notice. The
     * timeline only draws the button on rows that pass this, and the check is
     * repeated here because a button is not a permission.
     */
    public function destroy(Customer $customer, Interaction $interaction)
    {
        $this->authorize('update', $customer);

        abort_unless($interaction->loggedByHand(), 403);

        $interaction->delete();

        return response()->json([
            'updatableSlots' => [Timeline::slot($customer)],
            'message' => 'Registro apagado.',
        ]);
    }
}
