<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\OrganizationInvite;

/**
 * `/entrar/{code}` — a team's permanent join link, opened in a browser.
 *
 * The page creates nothing. Every account is created from a handset, so its one
 * action is the WhatsApp link carrying `ENTRAR <code>`: the sign-up conversation
 * joins the person to this team as a salesperson, with the handset bound and no
 * password. Somebody already signed in elsewhere is told the change happens on
 * the handset (`ENTRAR <code>`, then `TROCAR`), and somebody already on this
 * team is told so.
 *
 * The code in the path is the whole credential, and what bounds a leaked one is
 * what joining is allowed to do — a salesperson, never an administrator; no
 * password, so never a session on its own — plus rotation, which is instant for
 * everybody holding the old one.
 */
class JoinController extends Controller
{
    public function create(string $code)
    {
        // Read inside the invite's organization and left again, so a visitor
        // signed in elsewhere keeps their own tenant for the rest of the page.
        $invite = OrganizationInvite::forCode($code);
        $user = auth()->user();

        return view('auth.join', [
            'invite' => $invite,
            'organization' => $invite?->organization,
            'signedIn' => $user !== null,
            'alreadyMember' => $user !== null && $invite !== null && $user->organization_id === $invite->organization_id,
        ]);
    }
}
