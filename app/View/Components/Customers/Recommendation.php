<?php

namespace App\View\Components\Customers;

use App\Models\Customer;
use App\Services\Customers\RecommendationService;
use App\Support\Customers\Recommendation as Advice;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * "O que fazer agora" — the panel above "Quem é o cliente".
 *
 * It reads only what is already known ({@see RecommendationService::cached()})
 * and never computes on render. A customer screen is opened dozens of times a
 * day, often just to check a phone number, and a panel that thought for eight
 * seconds and spent a model call each time would be a tax on looking at
 * anything. The button is the consent.
 */
class Recommendation extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-recommendation-slot';

    public ?Advice $advice;

    public function __construct(public Customer $customer, ?Advice $advice = null)
    {
        $this->advice = $advice ?? app(RecommendationService::class)->cached($customer);
    }

    public static function slot(Customer $customer): array
    {
        return (new static($customer))->toSlot();
    }

    public function render()
    {
        return view('customers.partials.recommendation', ['slotId' => static::SLOT_ID]);
    }
}
