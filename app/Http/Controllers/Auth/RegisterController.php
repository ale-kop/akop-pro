<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Onboarding\AdvanceWhatsappOnboarding;
use App\Http\Controllers\Controller;

/**
 * "Criar conta" — a page with one action: the WhatsApp link that starts the
 * sign-up with `ENTRAR` already written.
 *
 * Every account is created from a handset now; no form here takes a name, an
 * address or a password. The page also names the other door, because the
 * commonest mistake is somebody who was invited founding an organization of
 * their own instead of opening the link a colleague sent them.
 */
class RegisterController extends Controller
{
    public function create()
    {
        return view('auth.register', [
            'signupUrl' => AdvanceWhatsappOnboarding::signupUrl(),
        ]);
    }
}
