<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\ChallengeWhatsappLogin;
use App\Actions\Onboarding\AdvanceWhatsappOnboarding;
use App\Http\Controllers\Auth\Concerns\ReturnsToTheRequestedPage;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The second half of a sign-in that has to be answered on WhatsApp — both
 * kinds: the hardened mode's, where the password already named the account,
 * and signing in from the handset alone, where whoever answers is the account
 * (`ChallengeWhatsappLogin::open()`). The session's `mode` says which.
 *
 * The person arrives here with their password already checked and **no session
 * of any kind** — what the session holds is the intent to sign in, not the
 * sign-in itself. Everything that could grant one lives in `complete()`, behind
 * three conditions that are re-read from the database on every poll rather than
 * trusted from the session:
 *
 * - the challenge is the one this browser opened (the code is the handle, so a
 *   stale tab cannot ride in on a later confirmation);
 * - it has been answered, from the handset paired to that account;
 * - it has not expired.
 *
 * Polling rather than pushing, because there is nothing to push with: the
 * confirmation arrives at Meta's webhook, in a different process, and the
 * browser waiting on it has no channel of its own. Which is also what keeps
 * the hardened mode free — nothing is sent on that path, so nothing is billed.
 */
class WhatsappLoginController extends Controller
{
    use ReturnsToTheRequestedPage;

    public function create(Request $request)
    {
        $pending = $this->pending($request);

        if (! $pending) {
            return redirect()
                ->route('login.create')
                ->with('status', 'Sua entrada expirou. Faça login de novo.');
        }

        return view('auth.whatsapp-login', [
            'code' => $pending['code'],
            'replyUrl' => ChallengeWhatsappLogin::replyUrl($pending['code']),
            'expiresInMinutes' => ChallengeWhatsappLogin::CODE_TTL_MINUTES,
            'unbound' => $this->isUnbound($pending),
            'signupUrl' => AdvanceWhatsappOnboarding::signupUrl(),
        ]);
    }

    /**
     * What the page polls: has the handset answered yet?
     *
     * Answers 200 with `waiting` while it has not, so the page can distinguish
     * "not yet" from "this challenge is gone" and say the right thing. A 4xx
     * for the ordinary waiting case would put an error toast on somebody who is
     * simply still walking to their phone.
     */
    public function status(Request $request, ChallengeWhatsappLogin $challenge)
    {
        $pending = $this->pending($request);

        if (! $pending) {
            return response()->json([
                'state' => 'expired',
                'redirect' => route('login.create'),
            ]);
        }

        if ($this->isUnbound($pending)) {
            return $this->unboundStatus($request, $challenge, $pending);
        }

        // Read fresh every time: `akop:superadmin --revoke` is not the only
        // thing that can change under a poll — the member can be removed, and
        // the challenge can time out while the tab sits open.
        $user = User::withoutGlobalScope('organization')->find($pending['user_id']);

        if (! $user || ! $challenge->isConfirmed($user, $pending['code'])) {
            return response()->json(['state' => 'waiting']);
        }

        return $this->complete($request, $user, $challenge, $pending);
    }

    /**
     * Signing in from the handset alone: whoever answered is who comes in.
     *
     * The challenge is spent before anything is decided, so one answer cannot
     * be replayed into a second session by a tab that kept polling — refused or
     * granted alike.
     *
     * **An account in the hardened mode is never signed in here.** It answered
     * from its handset, but its owner chose password *and* handset, and the
     * button would otherwise be a way around the password for every account
     * that turned the mode on. The page is sent to the password form instead.
     *
     * A session granted here is long on purpose — `remember` on, because
     * signing in costs a trip to the phone. It is announced on the handset with
     * the word that ends it, but not from here: the reply to the code already
     * did, the moment it was answered (`ChallengeWhatsappLogin::reply()`).
     */
    private function unboundStatus(
        Request $request,
        ChallengeWhatsappLogin $challenge,
        array $pending,
    ) {
        $code = $pending['code'];

        if (! $challenge->isOpen($code)) {
            $request->session()->forget('whatsapp_login');

            return response()->json([
                'state' => 'expired',
                'redirect' => route('login.create'),
            ]);
        }

        $userId = $challenge->answeredBy($code);

        if ($userId === null) {
            return response()->json(['state' => 'waiting']);
        }

        $challenge->close($code);
        $request->session()->forget('whatsapp_login');

        // Read fresh: the member may have been removed, or the handset
        // unpaired, between the answer and this poll.
        $user = User::withoutGlobalScope('organization')->find($userId);

        if (! $user?->hasVerifiedWhatsapp()) {
            return response()->json([
                'state' => 'expired',
                'redirect' => route('login.create'),
            ]);
        }

        if ($user->wantsWhatsappTwoFactor()) {
            $request->session()->flash('status', 'Sua conta usa o modo protegido: entre com e-mail e senha, e confirme pelo WhatsApp em seguida.');

            return response()->json([
                'state' => 'password',
                'redirect' => route('login.create'),
            ]);
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return $this->ready($user);
    }

    /**
     * Grants the session, and spends the challenge in the same breath.
     *
     * `forget()` before anything is returned, so one confirmation cannot be
     * replayed into a second sign-in by a tab that kept polling.
     */
    private function complete(
        Request $request,
        User $user,
        ChallengeWhatsappLogin $challenge,
        array $pending,
    ) {
        $challenge->forget($user);

        Auth::login($user, (bool) ($pending['remember'] ?? false));

        $request->session()->forget('whatsapp_login');
        $request->session()->regenerate();

        return $this->ready($user);
    }

    /**
     * Where a granted sign-in goes: the page that asked for it, or the home.
     */
    private function ready(User $user)
    {
        return response()->json([
            'state' => 'ready',
            'redirect' => $this->afterSignIn($user),
        ]);
    }

    /**
     * @return array{mode?: string, user_id?: int, code: string, remember?: bool}|null
     */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get('whatsapp_login');

        if (! is_array($pending) || ! isset($pending['code'])) {
            return null;
        }

        return $this->isUnbound($pending) || isset($pending['user_id']) ? $pending : null;
    }

    private function isUnbound(array $pending): bool
    {
        return ($pending['mode'] ?? null) === 'unbound';
    }
}
