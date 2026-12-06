<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\MagicLoginLink;
use App\Http\Controllers\Auth\Concerns\ReturnsToTheRequestedPage;
use App\Http\Controllers\Controller;
use App\Jobs\SendAccessNotice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The sign-in link the WhatsApp sign-up ends with ({@see MagicLoginLink}).
 *
 * Two verbs on purpose: the GET only asks, and the POST is what signs in. A GET
 * that granted a session would be spent by whatever fetched the URL first — a
 * link preview, a security scanner — and could be fired by any page.
 */
class MagicLoginController extends Controller
{
    use ReturnsToTheRequestedPage;

    public const EXPIRED = 'Esse link de acesso expirou ou já foi usado. Entre com o WhatsApp.';

    public function show(string $token, MagicLoginLink $links)
    {
        $user = $links->peek($token);

        if (! $user) {
            return redirect()->route('login.create')->with('status', self::EXPIRED);
        }

        return view('auth.link-login', [
            'firstName' => str($user->name)->before(' ')->toString(),
            'token' => $token,
        ]);
    }

    /**
     * A refusal answers like a success — a `redirect` to the login page, with
     * the sentence flashed there — because `ajax-post.js` follows `redirect`
     * only on a 2xx, and a modal over this page would leave the person on a
     * link that can no longer do anything.
     */
    public function store(Request $request, string $token, MagicLoginLink $links)
    {
        $user = $links->redeem($token);

        if (! $user) {
            $request->session()->flash('status', self::EXPIRED);

            return response()->json(['redirect' => route('login.create')]);
        }

        if ($user->wantsWhatsappTwoFactor()) {
            $request->session()->flash('status', 'Sua conta usa o modo protegido: entre com e-mail e senha, e confirme pelo WhatsApp em seguida.');

            return response()->json(['redirect' => route('login.create')]);
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        SendAccessNotice::dispatch($user->organization_id, $user->getKey(), SendAccessNotice::SIGNED_IN);

        return response()->json(['redirect' => $this->afterSignIn($user)]);
    }
}
