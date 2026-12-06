<?php

namespace App\Http\Controllers\WhatsApp;

use App\Actions\WhatsApp\CompleteEmbeddedSignup;
use App\Actions\WhatsApp\RecordSignupSession;
use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsApp\FinishSignupRequest;
use App\Http\Requests\WhatsApp\StoreSignupSessionRequest;
use App\Models\WhatsappAccount;
use App\Support\Tenancy;

/**
 * Meta's Embedded Signup, through the JS SDK popup: `session()` receives the
 * events and `finish()` receives the code.
 *
 * It renews lines already connected through Coexistence; a new number
 * connects through the direct connection. It is the only Meta flow, on purpose: Meta only
 * accepts Coexistence through the popup, because the popup is what produces
 * the "session logging". The redirect-hosted flow existed
 * here as a fallback and was removed: besides never being able to serve
 * Coexistence — with no popup there is no session event and no 24h import — it
 * connected the account from the `code` in a GET query string, with no `state`
 * nonce. A single link was enough to plant a third party's WABA in the
 * organization of whoever opened it.
 */
class EmbeddedSignupController extends Controller
{
    /**
     * The popup's channel 1: the session events.
     *
     * It arrives separately from the completion because most events have no
     * completion at all — a customer who gives up on the third screen produces
     * only this, and it is what support will read later.
     */
    public function session(StoreSignupSessionRequest $request, RecordSignupSession $record)
    {
        $this->authorize('renew', WhatsappAccount::class);

        // `input`, not `validated`: validated() returns only the keys that have
        // a rule, and the point of this table is to keep the whole event —
        // including the fields Meta adds tomorrow. The rules still apply as the
        // front door; whatever passes through them is stored as it came.
        $record->handle($request->input('payload'));

        return response()->json(['message' => 'Etapa registrada.'], 202);
    }

    /**
     * The popup's channel 2: the code, which becomes the customer's token.
     *
     * Everything past the authorization lives in `CompleteEmbeddedSignup`.
     * What stays here is what is genuinely this entry point's: a session
     * allowed to renew (`WhatsappAccountPolicy::renew`), and the wording of
     * the answer.
     */
    public function finish(
        FinishSignupRequest $request,
        CompleteEmbeddedSignup $complete,
        RecordSignupSession $recordSession,
    ) {
        $this->authorize('renew', WhatsappAccount::class);

        if ($request->hasSignupSession()) {
            $recordSession->handleOnce($request->sessionPayload());
        }

        // The session is recorded above even when the connection stops here: it
        // is the artifact App Review asks for, and it is what explains what
        // happened.
        $organization = Tenancy::current() ?? abort(403);

        [
            'accounts' => $accounts,
            'mixedPortfolios' => $mixedPortfolios,
        ] = $complete->handle(
            $organization,
            $request->validated('code'),
            $request->isCoexistence(),
            $request->phoneNumberId(),
        );

        return response()->json([
            'message' => $mixedPortfolios
                ? 'WhatsApp conectado: '.$complete->describe($accounts).'. Este número foi conectado a partir de um portfólio da Meta diferente dos outros já conectados — confirme se isso foi intencional.'
                : 'WhatsApp conectado: '.$complete->describe($accounts),
            'title' => 'WhatsApp',
            'type' => $mixedPortfolios ? 'warning' : 'success',
            'reload' => 1,
        ]);
    }
}
