/*------------------------------------------------
    Signing in over WhatsApp — the waiting half

    The screen is showing a code the person has to send from their own handset:
    either after their password checked out (the hardened mode), or as the whole
    sign-in ("Entrar com WhatsApp"). That confirmation arrives at Meta's webhook,
    in a different process entirely, so this page has nothing to be pushed on:
    it asks.

    Polling is also what keeps the hardened mode free: nothing is sent outbound
    for it — the screen advancing is the confirmation. A sign-in from the handset
    alone does get one message back, the server's "novo acesso" notice, sent
    after the fact and not by this page.

    **One question at a time, and the first final answer is the only one.** On a
    phone the person leaves this tab for WhatsApp, the browser freezes it, and
    on the way back an interval delivers its pile of ticks at once. Several
    polls then leave with the same guest cookie: the first signs in and sets the
    new session's cookie, the rest find the challenge spent, answer `expired`
    and send the *old* cookie back over it — and whichever lands last decides
    both the cookie and the redirect. The person is signed in, notified on the
    handset, and left on the login page. So the next poll is scheduled only once
    the previous one has answered, and nothing is read after a final state.
-------------------------------------------------*/

const INTERVAL_MS = 3000

// How long before the page says what silence on WhatsApp means — a number with
// no account is answered with nothing, and the page cannot tell that case from
// somebody still finding the chat.
const NO_ACCOUNT_HINT_MS = 60000

// `password` is an account in the hardened mode answering "Entrar com
// WhatsApp": not signed in, sent to the password form instead.
const FINAL_STATES = ['ready', 'expired', 'password']

// The page's one waiting session: its url, whether a poll is out, and whether
// a final answer has already been acted on.
let current = null
let timer = null

const label = () => document.querySelector('[data-ak-whatsapp-login-label]')

const stop = () => {
    clearTimeout(timer)
    timer = null
    current = null
}

const schedule = (session) => {
    clearTimeout(timer)
    timer = setTimeout(() => poll(session), INTERVAL_MS)
}

const finish = (session, data) => {
    session.done = true
    stop()

    if (data.state === 'expired' && label()) {
        label().textContent = 'Este código expirou. Redirecionando…'
    }

    if (data.redirect) window.location.href = data.redirect
}

const poll = async (session) => {
    if (session.done || session.inFlight) return

    session.inFlight = true
    clearTimeout(timer)

    let data = null

    try {
        const response = await fetch(session.url, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })

        data = await response.json()
    } catch {
        // A dropped connection is not a failed login — the code is still live
        // and the next tick will ask again.
    } finally {
        session.inFlight = false
    }

    // Replaced by a later init(), or already decided: this answer is stale.
    if (session !== current || session.done) return

    if (data && FINAL_STATES.includes(data.state)) return finish(session, data)

    schedule(session)
}

// Back from WhatsApp: ask now rather than at the next tick, so the screen moves
// the moment the person is looking at it again.
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && current) poll(current)
})

export function init() {
    const root = document.querySelector('[data-ak-whatsapp-login]')

    // One waiting session per page, even if init() runs again after a slot update.
    stop()

    if (!root) return

    current = { url: root.dataset.akWhatsappLogin, inFlight: false, done: false }

    schedule(current)

    const hint = document.querySelector('[data-ak-whatsapp-login-no-account]')

    if (hint) setTimeout(() => hint.classList.remove('hidden'), NO_ACCOUNT_HINT_MS)
}
