<?php

namespace App\View\Components\Organization;

use App\Models\WhatsappAccount;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class NumberList extends Component
{
    use Renderable;

    public const SLOT_ID = 'organization-numbers-slot';

    public Collection $numbers;

    public ?string $primaryBusinessId;

    /** The numbers the direct connection reads, listed beside the Coexistence ones and marked as such. */
    public Collection $linkedDevices;

    public function __construct(?Collection $numbers = null)
    {
        $this->numbers = $numbers ?? static::query();
        $this->primaryBusinessId = WhatsappAccount::primaryBusinessId();
        $this->linkedDevices = WhatsappLinkedDevice::live()->with('user:id,name')->orderBy('phone')->get();
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    /**
     * Unassigned first: it is the only state that calls for action — a number
     * that showed up in the WABA after the connection arrives like this, created
     * by the webhook.
     */
    public static function query(): Collection
    {
        return WhatsappNumber::with(['user:id,name', 'account:id,waba_id,token_expires_at,business_id'])
            ->orderByRaw('user_id IS NULL DESC')
            ->orderBy('display_phone_number')
            ->get();
    }

    public function render()
    {
        return view('organization.partials.number-list', ['slotId' => static::SLOT_ID]);
    }
}
