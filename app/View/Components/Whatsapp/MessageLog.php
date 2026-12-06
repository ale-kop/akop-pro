<?php

namespace App\View\Components\Whatsapp;

use App\Enums\InteractionType;
use App\Models\Interaction;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * Every WhatsApp message the organization has captured — inbound and the
 * Coexistence echoes of what was sent from the phone app — across all
 * customers, newest first.
 *
 * It exists for the same reason as the connect card and the API log: proving
 * the Cloud API integration actually works, this time end to end (a real
 * message arriving through the webhook), not just the connection.
 */
class MessageLog extends Component
{
    use Renderable;

    public const SLOT_ID = 'whatsapp-message-log-slot';

    public Collection $interactions;

    public function __construct(?Collection $interactions = null)
    {
        $this->interactions = $interactions ?? static::query();
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    public static function query(): Collection
    {
        // What went through Meta — every WhatsApp message carries a wamid and a
        // receipt, which is what this log exists to show. the direct connection's rows are
        // real messages that never did, so they would be evidence of nothing.
        return Interaction::where('type', InteractionType::WhatsApp)
            ->where(fn ($query) => $query
                ->whereNull('metadata->source')
                ->orWhere('metadata->source', '!=', Interaction::SOURCE_LINKED_DEVICE))
            // Nobody's colleague conversation but the viewer's own: the
            // relation reaches threads, and this screen lists for a person.
            ->whereHas('customer', fn ($customer) => $customer->visibleTo(auth()->user()))
            ->with('customer:id,name,whatsapp_number')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();
    }

    public function render()
    {
        return view('whatsapp.partials.message-log', ['slotId' => static::SLOT_ID]);
    }
}
