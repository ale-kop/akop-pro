import { updateSlots } from './ajax-slot.js'

const PENDING_STATUSES = ['pending', 'processing']

// Twenty minutes, and the number is not arbitrary: the slowest polled job
// (AnalyzeConversationHistory) can legitimately take 3 × 120s of timeout plus its
// backoff, a little under eight minutes, and it only starts counting once a
// worker picks it up. Twenty leaves room for a deep queue on top of that and is
// still a bound.
//
// It exists because the *unbounded* version had no way to end. `data-status`
// only leaves `pending` when something writes a final state, and the job's
// `failed()` is what writes it — so when the queue worker itself is the thing
// that died, nothing ever does. The old module then asked a dead process for a
// result every three seconds, for as long as the tab stayed open.
const GIVE_UP_AFTER = 20 * 60 * 1000

const timers = new WeakMap()

// Keyed by poll URL rather than by element, because the element does not
// survive: every tick that comes back still pending re-renders the slot through
// updateSlots() and init() arms a *new* node. A deadline stored per element
// would be reset by the very polling it is supposed to bound.
const deadlines = new Map()

export function init() {
    document.querySelectorAll('[data-ak-poll-slot]').forEach((el) => {
        if (timers.has(el)) return

        const url = el.dataset.pollUrl

        if (!PENDING_STATUSES.includes(el.dataset.status)) {
            // Reached a final state: forget the deadline so that asking for a
            // new generation later starts its own clock instead of inheriting
            // an expired one.
            deadlines.delete(url)
            return
        }

        // `data-poll-endless` is for a slot that has no finished state to reach
        // — the WhatsApp evidence screen's message log tails new messages for as
        // long as the page is open, and is deliberately `processing` forever.
        // Bounding it would stop the live view it exists to be.
        if (!el.hasAttribute('data-poll-endless')) {
            if (!deadlines.has(url)) deadlines.set(url, Date.now() + GIVE_UP_AFTER)

            if (Date.now() > deadlines.get(url)) return
        }

        timers.set(el, setInterval(() => tick(el), 3000))
    })
}

async function tick(el) {
    if (!document.body.contains(el)) {
        stop(el)
        return
    }

    const url = el.dataset.pollUrl
    const deadline = deadlines.get(url)

    if (deadline && Date.now() > deadline) {
        stop(el)
        giveUp()
        return
    }

    let data
    let status
    try {
        const response = await fetch(url, { headers: { Accept: 'application/json' } })
        status = response.status
        data = await response.json()
    } catch {
        return // network hiccup — try again on the next tick
    }

    // A failed answer is a hiccup too — a deploy, a worker restarting. It used
    // to stop the polling for good, silently: the body has no slots, so
    // nothing was redrawn and nothing re-armed. The deadline still bounds it.
    if (!isAnswer(status)) return

    stop(el)

    // The session ended while the slot was waiting — pairing a different
    // handset revokes every session, this one included. Same answer as
    // ajax-post.js: follow the server to the login page rather than leave a
    // card waiting on something that can no longer report back.
    if (status === 401) {
        window.location.href = data.redirect || '/login'
        return
    }

    // Replaces `el`; initAllModules() runs again as part of that and re-arms
    // polling only if the freshly rendered element is still pending and inside
    // its deadline.
    updateSlots(data)
}

// 401 is let through on purpose: a dead session is answered below, by going
// to the login page, not by asking again.
function isAnswer(status) {
    return (status >= 200 && status < 300) || status === 401
}

function stop(el) {
    clearInterval(timers.get(el))
    timers.delete(el)
}

/**
 * Deliberately not phrased as a failure. Reaching the deadline means nobody
 * answered in twenty minutes, which is *usually* a stopped worker but is also
 * what a badly backed-up queue looks like from here — and the browser cannot
 * tell those apart. Saying "deu erro" would be a guess presented as a fact, and
 * the work may well still be running.
 */
function giveUp() {
    Toast.open({
        title: 'Ainda processando',
        content: 'Isso está demorando mais que o normal. Recarregue a página em alguns minutos para ver o resultado.',
        type: 'warning',
    })
}
