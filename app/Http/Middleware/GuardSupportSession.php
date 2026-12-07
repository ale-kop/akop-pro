<?php

namespace App\Http\Middleware;

use App\Enums\SupportAction;
use App\Support\Superadmin\SupportSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What support may do inside somebody else's organization, and the record of
 * what it did.
 *
 * On the `web` group rather than on a route, deliberately: a rule listed per
 * controller is a rule a new controller does not have. Everything an
 * authenticated person can reach passes through here, so a screen added next
 * month is covered without being told about.
 *
 * Three jobs, in order of how badly each would be missed:
 *
 * 1. **Refuse what must never happen under support**, writes enabled or not.
 * 2. **Refuse every write until writing is switched on** — the read/write split
 *    the whole feature is built around.
 * 3. **Record every attempt that was not a plain read**, refused ones included.
 *    A refusal is the more interesting half of an audit trail.
 */
class GuardSupportSession
{
    /**
     * Never, at any point in a support visit — not even with writes enabled.
     *
     * Each of these does something a support agent has no business doing on
     * somebody's behalf, and each is irreversible or identity-shaped:
     *
     * - `whatsapp.signup.*` — Embedded Signup binds a WABA through the popup
     *   the *agent's own browser* opens, against Meta credentials the agent is
     *   signed into. What gets connected would be whatever account the agent
     *   happens to have, permanently, to the customer's organization.
     * - `profile.password.update` and `profile.password.link` — the project's
     *   oldest invariant is that nobody but the account holder ever sets a
     *   password, and the second mails the link that sets the first one.
     *   Support mode is exactly the back door that rule exists to keep shut.
     * - `organization.members.destroy` — removing an identity is not support,
     *   and it kills any live signed link the member holds, which cannot be
     *   undone (a signature cannot be reissued to the same URL). Creating one
     *   is not on the list because no route does any more: people join from
     *   their own handset.
     * - `profile.linked-device.*` — linking a seller's WhatsApp to the direct connection, or
     *   removing it, is the seller's own act on their own phone: the code is
     *   typed on that handset and the risk is theirs to accept. Staff never
     *   link anybody's WhatsApp (direct-connection/README.md, "Pairing").
     */
    private const NEVER = [
        'whatsapp.signup.*',
        'profile.password.update',
        'profile.password.link',
        'organization.members.destroy',
        'profile.linked-device.*',
    ];

    /**
     * Reachable even while read-only, because refusing them would trap the
     * agent inside the visit.
     */
    private const ALWAYS = [
        // All three support controls, not only leaving. Entering another
        // organization is not a write to *this* one, and it re-confirms the
        // password on its own; refusing it would mean leaving first for no
        // reason other than that this middleware could not tell the difference.
        'superadmin.support.*',
        // Signing out ends the visit with the session.
        'login.destroy',
        // Reading a conversation somebody shared with the agent. It writes
        // nothing — not to this organization, not to the session — and it is
        // a POST only so that its token travels in the body: recorded below,
        // the row keeps the path and the payload's keys, never the token.
        'shared-conversation.open',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! SupportSession::isActive()) {
            return $next($request);
        }

        $name = $request->route()?->getName() ?? '';

        if ($this->matches($name, self::NEVER)) {
            SupportSession::record(SupportAction::Refused, $request, ['status' => 403]);

            abort(403, 'Esta ação não pode ser feita a partir do modo de suporte.');
        }

        if ($this->isWrite($request) && ! $this->matches($name, self::ALWAYS) && ! SupportSession::allowsWrites()) {
            SupportSession::record(SupportAction::Refused, $request, ['status' => 403]);

            abort(403, 'O modo de suporte está em leitura. Libere a edição para alterar dados desta organização.');
        }

        $response = $next($request);

        // After the response, so the record says what actually happened —
        // a 422 from validation is a different fact from a 200.
        // Support's own controls are excluded: entering, unlocking and leaving
        // already write a line of their own, under their own action name, and
        // recording them twice would put `request` rows in the log that mean
        // nothing on their own.
        if ($this->isWrite($request) && ! $this->matches($name, ['superadmin.support.*'])) {
            SupportSession::record(SupportAction::Request, $request, [
                'status' => $response->getStatusCode(),
                // Keys, never values. See the migration for why this table in
                // particular must not carry a customer's data.
                'payload_keys' => array_keys($request->except(['_token', '_method'])),
            ]);
        }

        return $response;
    }

    /**
     * A read is a safe method, and nothing else. `GET`/`HEAD`/`OPTIONS` are the
     * only verbs this app uses that change nothing — every filter and every
     * search is a GET, so nothing legitimate is caught by this.
     */
    private function isWrite(Request $request): bool
    {
        return ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matches(string $name, array $patterns): bool
    {
        return $name !== '' && str($name)->is($patterns);
    }
}
