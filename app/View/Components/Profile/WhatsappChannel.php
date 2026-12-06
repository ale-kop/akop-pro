<?php

namespace App\View\Components\Profile;

use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Support\WhatsApp\PhoneNumber;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * "Meu WhatsApp" in the account modal — what there is to adjust once the
 * handset is registered: the notices, the hardened sign-in, disconnecting.
 *
 * Registering the handset and connecting the business line are not here any
 * more. They are the two steps of the setup card on the home
 * (`WhatsappSetup`), where somebody sees both and how many are left; before
 * that they lived one here and one in `/organization`, and nobody saw the two
 * together. Unpaired, this card says where to go instead.
 */
class WhatsappChannel extends Component
{
    use Renderable;

    public const SLOT_ID = 'whatsapp-channel-slot';

    public function __construct(public User $user) {}

    public static function slot(User $user): array
    {
        return (new static($user))->toSlot();
    }

    public function render()
    {
        return view('profile.partials.whatsapp-channel', [
            'slotId' => static::SLOT_ID,
            'user' => $this->user,
            'paired' => $this->user->hasVerifiedWhatsapp(),
            'assistantNumber' => PhoneNumber::normalize(config('services.whatsapp.assistant.number')),
            'businessNumber' => $this->businessNumber(),
            'linkedDevice' => WhatsappLinkedDevice::live()->where('user_id', $this->user->id)
                ->whereIn('status', ['connected', 'reconnecting'])->first(),
        ]);
    }

    /**
     * The salesperson's own line inside the organization's WABA, if they have
     * one.
     *
     * `first()` and not a count: the product's model is one number per
     * salesperson, and where a second exists the card is not the place that
     * resolves it — the team screen shows every number with its owner.
     */
    private function businessNumber(): ?WhatsappNumber
    {
        return $this->user->whatsappNumbers()->first();
    }
}
