<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\ChallengeWhatsappLogin;
use App\Enums\SupportAction;
use App\Http\Controllers\Auth\Concerns\ReturnsToTheRequestedPage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Support\Superadmin\SupportSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    use ReturnsToTheRequestedPage;

    public function create(Request $request)
    {
        return view('auth.login', [
            // Nowhere to send the code without AKOP Pro's own number, so the
            // button is not offered rather than offered and dead.
            'whatsappAvailable' => filled(config('services.whatsapp.assistant.number')),
        ]);
    }

    public function store(LoginRequest $request, ChallengeWhatsappLogin $challenge)
    {
        // `validate()` and not `attempt()`: with a second factor configured, a
        // correct password must not by itself produce a session. `attempt()`
        // signs the person in and would leave the factor as something to undo
        // afterwards — and an `Auth::logout()` on the next line is one early
        // `return` away from being skipped.
        if (! Auth::validate($request->only('email', 'password'))) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        /** @var User $user */
        $user = Auth::getLastAttempted();

        if ($user->wantsWhatsappTwoFactor()) {
            return $this->challengeWhatsapp($request, $user, $challenge);
        }

        Auth::login($user, $request->boolean('remember'));

        $request->session()->regenerate();

        return response()->json([
            'redirect' => $this->afterSignIn($user),
        ]);
    }

    /**
     * Holds the sign-in open until the person answers on their own handset.
     *
     * Nothing about the session is granted here — what is stored is the
     * *intent* to sign in: which account, which challenge, and whether the
     * "remember me" box was ticked. The session id is regenerated on the way
     * in, so a fixated pre-login session cannot be the one that later receives
     * the authenticated one.
     */
    private function challengeWhatsapp(Request $request, User $user, ChallengeWhatsappLogin $challenge)
    {
        $code = $challenge->issue($user);

        $request->session()->regenerate();

        $request->session()->put('whatsapp_login', [
            'user_id' => $user->getKey(),
            'code' => $code,
            'remember' => $request->boolean('remember'),
        ]);

        return response()->json([
            'redirect' => route('login.whatsapp.create'),
        ]);
    }

    /**
     * "Entrar com WhatsApp" — signing in from the handset, no password.
     *
     * Opens a challenge that names no account and keeps only its code in the
     * session: the browser never says who it is trying to be, so there is
     * nothing here to enumerate. Whoever answers it from a verified handset is
     * who `WhatsappLoginController::status()` signs in. Regenerated for the
     * reason `challengeWhatsapp()` gives — a fixated session must not be the one
     * that later receives the authenticated one.
     */
    public function storeWhatsapp(Request $request, ChallengeWhatsappLogin $challenge)
    {
        $code = $challenge->open();

        $request->session()->regenerate();

        $request->session()->put('whatsapp_login', [
            'mode' => 'unbound',
            'code' => $code,
        ]);

        return response()->json([
            'redirect' => route('login.whatsapp.create'),
        ]);
    }

    public function destroy(Request $request)
    {
        // Signing out in the middle of a support visit ends the visit, and the
        // record has to say so while there is still a person to name in it.
        if (SupportSession::isActive()) {
            SupportSession::record(SupportAction::Exit, $request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login.create');
    }
}
