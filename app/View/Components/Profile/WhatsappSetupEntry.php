<?php

namespace App\View\Components\Profile;

use App\Models\User;

/**
 * Where the WhatsApp setup stands, on the home: one card that opens the flow
 * (`WhatsappSetup`) in `#focus-modal`, or one line of status once both steps
 * are done.
 *
 * The steps themselves used to be drawn open right here, between the greeting
 * and the customers — so the one thing a new account has to finish shared the
 * screen with everything it does not need yet. The card now says how far along
 * the person is and what comes next, and the work happens in the modal, away
 * from the rest of the app.
 *
 * It reads the same facts as the flow, which is why it extends it, and never
 * carries `data-ak-wa-signup`: `whatsapp-signup.js` reads the first one in the
 * document, and a copy here would win over the modal's.
 *
 * `autoOpen` is the person's first visit to their own home
 * (`users.whatsapp_setup_offered_at`, stamped by `ProfileController::show`):
 * the flow then opens by itself, once, if there is anything left to do. Only
 * the page passes it — `slot()` builds the card without it, so a re-render
 * from the poll can never open the modal a second time.
 */
class WhatsappSetupEntry extends WhatsappSetup
{
    public const SLOT_ID = 'whatsapp-setup-entry-slot';

    public function __construct(User $user, public bool $autoOpen = false)
    {
        parent::__construct($user);
    }

    public function render()
    {
        return view('profile.partials.whatsapp-setup-entry', $this->facts(withPairing: false));
    }
}
