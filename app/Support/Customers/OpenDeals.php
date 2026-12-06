<?php

namespace App\Support\Customers;

use App\Models\Customer;
use App\Models\Deal;
use Illuminate\Support\Collection;

/**
 * What is open with this customer right now, in one line.
 *
 * The **Live** half of what somebody is told about a customer, and the reason
 * it has a class of its own is that all three surfaces have to say the same
 * thing: the customer's screen, the list preview panel, and the assistant's
 * reply on a phone. It is read straight out of `deals` — no model, no cache,
 * nothing stored — so unlike everything else written about a customer it
 * cannot be out of date.
 *
 * It exists because of what the answer above it looks like without it. "⏳
 * Aguardando — depois do comitê na sexta" is a complete sentence and a useless
 * one to somebody carrying forty accounts: which committee, about what? On the
 * customer's screen the deal is in a panel further down; on WhatsApp there is
 * no further down.
 *
 * `Customer::soleOpenDeal()` answers a narrower question — it is `limit(2)` and
 * returns null for both "none" and "more than one", which is right for a prompt
 * that wants a single deal or nothing, and cannot say "three".
 */
final class OpenDeals
{
    /**
     * @param  Deal|null  $sole  the one open deal, when there is exactly one
     */
    private function __construct(
        public readonly ?Deal $sole,
        public readonly int $count,
    ) {}

    public static function for(Customer $customer): self
    {
        /** @var Collection<int, Deal> $deals */
        $deals = $customer->deals()->open()->with('stage')->get();

        return new self(
            sole: $deals->count() === 1 ? $deals->first() : null,
            count: $deals->count(),
        );
    }

    /**
     * The anchor line, or null when there is nothing open to anchor to.
     *
     * **The value appears only when somebody actually stated it.** On an open
     * deal `value_cents` is almost always `DealValueSource::Extracted` — a
     * figure a model read out of a message, which is as likely to be the
     * competitor's price as ours. `hasStatedValue()` is the same guard
     * `DashboardOverviewService` uses to keep such a figure out of a pipeline
     * total, and the argument is stronger here: this line sits directly under
     * the customer's name and is read in a glance. The pipeline list can afford
     * to print `R$ 45k?` and invite a correction; a line somebody reads on the
     * way into a call cannot.
     */
    public function label(): ?string
    {
        if ($this->count === 0) {
            return null;
        }

        if (! $this->sole) {
            return "{$this->count} negócios em aberto";
        }

        return collect([
            $this->sole->title,
            $this->sole->hasStatedValue()
                ? 'R$ '.number_format($this->sole->value_cents / 100, 0, ',', '.')
                : null,
            $this->sole->stage?->name,
        ])->filter()->implode(' · ');
    }
}
