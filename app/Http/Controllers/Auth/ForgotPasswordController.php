<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController extends Controller
{
    public function create()
    {
        return view('auth.forgot-password');
    }

    /**
     * The answer never varies with the outcome.
     *
     * Reporting "we found no account with this e-mail" turns the recovery form
     * into a way of finding out who is a customer here — no login required, no
     * rate limit worth the name. `RESET_THROTTLED` leaks the same thing more
     * quietly: being asked to wait only ever happens to an address that exists.
     *
     * So all three outcomes answer `passwords.sent`, which is Laravel's own
     * default. The cost is real and accepted: somebody who mistypes their
     * address waits for an e-mail that will never arrive, with nothing on
     * screen to tell them. Delivery is the only channel that knows.
     *
     * **Verified addresses only**, and an unverified one is answered exactly
     * like an unknown one. With the handset as identity an address is something
     * anybody holding the phone can type, and a recovery link mailed to one
     * nobody proved would hand the account to whoever typed it. Filtered at the
     * lookup rather than only at the send (`User::sendPasswordResetNotification()`
     * refuses too), so no token is minted for a mail that will never go.
     */
    public function store(ForgotPasswordRequest $request)
    {
        Password::sendResetLink([
            'email' => $request->validated('email'),
            'verified' => fn (Builder $query) => $query->whereNotNull('email_verified_at'),
        ]);

        return response()->json([
            'message' => __(Password::RESET_LINK_SENT),
            'type' => 'success',
        ]);
    }
}
