<?php

namespace App\View\Components\Profile;

use App\Actions\Auth\VerifyEmailAddress;
use App\Models\User;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * The account's e-mail in "Sua conta" — optional, and worth something only once
 * it is verified.
 *
 * Three states, and the screen has to say which: confirmed (recovery and the
 * account's notices go there), waiting for a code (the address typed is not on
 * the account yet — the old one still is), and unconfirmed (an address that
 * arrived some other way, a WhatsApp sign-up or an administrator's typing, that
 * nobody has proved and that therefore receives nothing).
 */
class EmailAddress extends Component
{
    use Renderable;

    public const SLOT_ID = 'profile-email-slot';

    public function __construct(public User $user) {}

    public static function slot(User $user): array
    {
        return (new static($user))->toSlot();
    }

    public function render()
    {
        return view('profile.partials.email-address', [
            'slotId' => static::SLOT_ID,
            'user' => $this->user,
            'verified' => $this->user->mailableAddress() !== null,
            'pending' => app(VerifyEmailAddress::class)->pending($this->user),
            'ttl' => VerifyEmailAddress::CODE_TTL_MINUTES,
        ]);
    }
}
