<?php

namespace App\View\Components\Customers;

use App\Models\ConversationInsight as ConversationInsightModel;
use App\Models\Customer;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Carbon;
use Illuminate\View\Component;

/**
 * "Quem é o cliente" on the customer page — the one section about the person,
 * drawn by the conversation read (docs-and-specs/customer-ficha-phase-2.md).
 * It was "Histórico de conversas", behind a disclosure, while an on-demand
 * briefing held that title; the briefing is gone.
 *
 * **Two rows, read for two different things.** What the panel *shows* is the
 * last read that finished ({@see Customer::latestReadConversationInsight()});
 * what it *polls on* is the newest row whatever its state
 * ({@see Customer::latestConversationInsight()}). They were one row, and the
 * newest is an empty `pending` one for twenty minutes after each message worth
 * reading — so the page hid the summary on record behind "Lendo o histórico…"
 * exactly when the customer had just written, and a failed read, whose content
 * is null, read as "Ainda não há histórico suficiente".
 */
class ConversationInsight extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-conversation-insight-slot';

    /** The summary on screen: the last read that finished, or none yet. */
    public ?ConversationInsightModel $read;

    /** What the newest row says is happening: pending, processing, failed, done — or idle with no row. */
    public string $status;

    public ?string $coveredUntilLabel;

    public function __construct(public Customer $customer)
    {
        $latest = $customer->latestConversationInsight;

        $this->read = $customer->latestReadConversationInsight;
        $this->status = $latest->status ?? 'idle';

        $coveredUntil = $this->read?->content['covered_until'] ?? null;
        $this->coveredUntilLabel = $coveredUntil ? Carbon::parse($coveredUntil)->format('d/m/Y') : null;
    }

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    public function render()
    {
        return view('customers.partials.conversation-insight', ['slotId' => static::SLOT_ID]);
    }
}
