/*------------------------------------------------
    Who the panel is about, once the name has scrolled away

    `[data-ak-identity]` is the header of a customer's panel. While the row
    with the customer's name (`[data-identity-anchor]`) is on screen it says
    "Cliente"; once that row has scrolled out of the panel's
    `[data-panel-scroll]`, it is `data-stuck="true"` and the header shows the
    photo and the name instead (x-customers.identity-bar, all CSS).

    Pressing the name (`[data-identity-toggle]`) sets `data-open` and drops the
    registration data down. It folds back by itself once the reading moves on —
    a little further down than where it was opened — and whenever the name is
    back on screen. Scrolling up keeps it open: that is somebody going back to
    look at it, and the point it folds from moves up with them.

    The state lives on the header, never on the slot inside it: the slot is
    redrawn after every edit of the customer, and the drop-down must not fold
    shut under somebody who is reading it.
-------------------------------------------------*/

// How far past the point it was opened the reading has to move for the
// details to fold back. Enough that a nudge of the wheel does not do it.
export const FOLD_AFTER = 48

const states = new WeakMap()

function scrollerOf(root) {
    return root.closest('[data-panel-content]')?.querySelector('[data-panel-scroll]') ?? null
}

function stateOf(root) {
    if (!states.has(root)) states.set(root, {openedAt: 0, ticking: false})

    return states.get(root)
}

function setOpen(root, open) {
    root.dataset.open = open ? 'true' : 'false'
    root.querySelector('[data-identity-toggle]')?.setAttribute('aria-expanded', open ? 'true' : 'false')
}

function sync(root) {
    const state = stateOf(root)
    state.ticking = false

    const scroller = scrollerOf(root)
    const anchor = scroller?.querySelector('[data-identity-anchor]')
    if (!anchor) return

    const stuck = anchor.getBoundingClientRect().bottom <= scroller.getBoundingClientRect().top
    root.dataset.stuck = stuck ? 'true' : 'false'

    if (root.dataset.open !== 'true') return

    const y = scroller.scrollTop
    if (!stuck || y > state.openedAt + FOLD_AFTER) {
        setOpen(root, false)
    } else if (y < state.openedAt) {
        state.openedAt = y
    }
}

document.addEventListener('click', (e) => {
    const toggle = e.target.closest('[data-identity-toggle]')
    const root = toggle?.closest('[data-ak-identity]')
    if (!root) return

    const open = root.dataset.open !== 'true'
    stateOf(root).openedAt = scrollerOf(root)?.scrollTop ?? 0
    setOpen(root, open)
})

const initialized = new WeakSet()

export function init() {
    document.querySelectorAll('[data-ak-identity]').forEach((root) => {
        // A redrawn slot brings a toggle that knows nothing of the state.
        setOpen(root, root.dataset.open === 'true')

        if (initialized.has(root)) return
        initialized.add(root)

        const scroller = scrollerOf(root)
        if (!scroller) return

        scroller.addEventListener('scroll', () => {
            const state = stateOf(root)
            if (state.ticking) return
            state.ticking = true
            requestAnimationFrame(() => sync(root))
        }, {passive: true})

        sync(root)
    })
}
