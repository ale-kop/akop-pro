<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\VerifyEmailAddress;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\AcceptInvitationRequest;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Where an invited member sets their own password for the first time.
 *
 * Two things guard these actions, and neither is the session — the visitor
 * arrives with none:
 *
 * 1. The signature on the URL, validated by the `signed` middleware. It covers
 *    the user id, so swapping the number in the address invalidates it. This
 *    matters more than it looks: `BelongsToOrganization`'s global scope adds no
 *    constraint when there is no tenant, so without the signature the route
 *    would resolve any user in the database by id.
 * 2. The account still being pending. Accepting sets a password, and a password
 *    already set means the link was used (or the person has an account of their
 *    own) — either way this is not the way in. That is what makes the link
 *    single-use without any token to invalidate.
 */
class InvitationController extends Controller
{
    public function __construct(
        private readonly VerifyEmailAddress $verifyEmail,
    ) {}

    public function create(User $user)
    {
        if ($user->hasAcceptedInvitation()) {
            return $this->alreadyAccepted();
        }

        return view('auth.accept-invitation', ['user' => $user]);
    }

    public function store(AcceptInvitationRequest $request, User $user)
    {
        if ($user->hasAcceptedInvitation()) {
            // The form is AJAX, so this answers in the app's toast shape with a
            // `redirect` — a bare 302 here would be a response `ajax-post.js`
            // does not know how to read.
            return response()->json([
                'message' => 'Este convite já foi usado. Entre com sua senha ou use "esqueci a senha".',
                'title' => 'Convite já usado',
                'type' => 'warning',
                'redirect' => route('login.create'),
            ], 409);
        }

        // The `hashed` cast does the hashing.
        $user->update(['password' => $request->validated('password')]);

        // Opening this link and choosing a credential proves the inbox it was
        // mailed to, which is the address on the account — from here on it
        // counts (`User::mailableAddress()`), recovery included.
        $this->verifyEmail->markConfirmed($user);

        // Straight in — this is the person's first contact with the product, and
        // they have just proved they hold the inbox and chosen the credential.
        // No `logoutOtherDevices()`: the account has never been used anywhere.
        Auth::login($user);

        // `reload => 1` alongside `goToURL`, exactly as `RegisterController`
        // does — and it is not decoration. `ajax-post.js` reads `goToURL` only
        // inside the `reload === 1` branch of `showSuccessAlert()`; without it
        // the response falls through to a toast and the person who has just
        // chosen their password is left sitting on the invitation form with no
        // way forward. `redirect` is the unconditional key, but it navigates
        // before the welcome can be read, and this is the one screen where
        // there is something worth saying first.
        return response()->json([
            'message' => 'Senha definida. Bem-vindo ao '.config('app.name').'!',
            'title' => 'Tudo pronto',
            'type' => 'success',
            'reload' => 1,
            'goToURL' => route('profile.show', $user),
        ]);
    }

    /**
     * A used link is not an error worth a stack trace — the account exists and
     * the person just needs to sign in.
     */
    private function alreadyAccepted()
    {
        return redirect()
            ->route('login.create')
            ->with('status', 'Este convite já foi usado. Entre com sua senha ou use "esqueci a senha".');
    }
}
