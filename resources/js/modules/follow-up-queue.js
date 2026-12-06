/*
 * "Para decidir hoje", on the home: one card on top, the rest as a pile.
 *
 * Every card is already in the markup (`profile/partials/follow-ups.blade.php`),
 * so this module only decides two things, both as data attributes the Blade
 * styles: which card is showing (`data-state` on `[data-queue-card]`) and how
 * each page of the pile is drawn (`data-look` on `[data-queue-pick]`). It never
 * builds markup — moving between cards reorders the rows that are there.
 *
 * The pile lays itself out as a list while it is hovered with a mouse or
 * reached from the keyboard. A phone has no hover, so there the first tap lays
 * it out and the second picks a card.
 *
 * Answering is not done here: the buttons are ordinary `data-ak-ajax` ones and
 * the response is the slot again. The one exception is the WhatsApp link, which
 * must open as a link (a new tab, the seller's own app) and still record the
 * answer — so it presses the hidden button beside it and lets the link go.
 */

const ROOT = '[data-ak-follow-up-queue]'
const LEAVE_MS = 180

const initialized = new WeakSet()

const touchOnly = () => window.matchMedia?.('(hover: none)').matches === true

function cardsOf(root) {
    return [...root.querySelectorAll('[data-queue-card]')]
}

function currentOf(root) {
    const index = cardsOf(root).findIndex((card) => card.dataset.state !== 'hidden' && card.dataset.state !== 'leaving')

    return index < 0 ? 0 : index
}

/**
 * How each row of the pile is drawn with `current` on top: the next card is
 * named, two more show as edges, the rest are tucked away — or, with the pile
 * open, every card but the current one is a row of the list.
 */
export function looks(total, current, open) {
    const order = []

    for (let step = 1; step < total; step++) {
        order.push({index: (current + step) % total, look: open ? 'open' : (['front', 'edge1', 'edge2'][step - 1] ?? 'tucked'), first: step === 1})
    }

    order.push({index: current, look: 'self', first: false})

    return order
}

function drawPile(root) {
    const pile = root.querySelector('[data-queue-pile]')
    if (!pile) return

    const rows = new Map([...pile.querySelectorAll('[data-queue-pick]')].map((row) => [Number(row.dataset.queuePick), row]))
    const close = pile.querySelector('[data-queue-pile-close]')
    const open = pile.dataset.open !== 'false'

    looks(rows.size, currentOf(root), open).forEach(({index, look, first}) => {
        const row = rows.get(index)
        if (!row) return

        row.dataset.look = look
        row.dataset.first = String(first)
        // Moving the node, not rebuilding it: the order of the pile is the
        // order the cards come up in.
        pile.insertBefore(row, close)
    })
}

function setOpen(root, value) {
    const pile = root.querySelector('[data-queue-pile]')
    if (!pile || pile.dataset.open === value) return

    pile.dataset.open = value
    drawPile(root)
}

function drawControls(root, current) {
    const total = cardsOf(root).length
    const position = root.querySelector('[data-queue-position]')

    if (position) position.textContent = String(current + 1)

    root.querySelectorAll('[data-queue-step]').forEach((button) => {
        const target = current + Number(button.dataset.queueStep)
        button.disabled = target < 0 || target >= total
    })
}

/**
 * Puts card `index` on top. The one leaving goes up and out; the new one rises
 * out of the pile, where it was.
 */
export function show(root, index, {animate = true} = {}) {
    const cards = cardsOf(root)
    if (!cards[index]) return

    const from = cards[currentOf(root)]
    const to = cards[index]

    const finish = () => {
        cards.forEach((card) => {
            if (card !== to) card.dataset.state = 'hidden'
        })
        to.dataset.state = animate ? 'entering' : 'current'
        drawControls(root, index)
        drawPile(root)

        if (animate) {
            requestAnimationFrame(() => requestAnimationFrame(() => {
                to.dataset.state = 'current'
            }))
        }
    }

    setOpen(root, 'false')

    if (!animate || from === to || reducedMotion()) {
        animate = animate && from !== to && !reducedMotion()
        finish()
        return
    }

    from.dataset.state = 'leaving'
    setTimeout(finish, LEAVE_MS)
}

const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true

document.addEventListener('click', (e) => {
    const root = e.target.closest(ROOT)
    if (!root) return

    const step = e.target.closest('[data-queue-step]')
    if (step) {
        e.preventDefault()
        show(root, currentOf(root) + Number(step.dataset.queueStep))
        return
    }

    const pick = e.target.closest('[data-queue-pick]')
    if (pick) {
        e.preventDefault()
        const pile = root.querySelector('[data-queue-pile]')

        if (touchOnly() && pile?.dataset.open === 'false') {
            setOpen(root, 'tap')
            return
        }

        show(root, Number(pick.dataset.queuePick))
        return
    }

    if (e.target.closest('[data-queue-pile-close]')) {
        e.preventDefault()
        setOpen(root, 'false')
        return
    }

    // The link itself opens the chat; the hidden button records the answer.
    // Not `preventDefault()`: the new tab is the point.
    const send = e.target.closest('[data-ak-follow-up-send]')
    if (send) {
        document.getElementById(send.dataset.akFollowUpSend)?.click()
    }
})

// A middle click opens the chat in a background tab and fires no `click`, so
// without this the conversation was opened and nothing was recorded. Only the
// middle button: `auxclick` fires for every non-primary one, and a right-click
// to copy the link opened nothing.
document.addEventListener('auxclick', (e) => {
    if (e.button !== 1) return
    const send = e.target.closest?.('[data-ak-follow-up-send]')
    if (send && send.closest(ROOT)) document.getElementById(send.dataset.akFollowUpSend)?.click()
})

// Hover, with a mouse only: on a touch screen a tap leaves `:hover` behind, and
// a pile opened by that would not close again.
document.addEventListener('pointerover', (e) => {
    if (e.pointerType !== 'mouse') return
    const pile = e.target.closest?.('[data-queue-pile]')
    if (pile && pile.dataset.open === 'false') setOpen(pile.closest(ROOT), 'hover')
})

document.addEventListener('pointerout', (e) => {
    if (e.pointerType !== 'mouse') return
    const pile = e.target.closest?.('[data-queue-pile]')
    if (pile && pile.dataset.open === 'hover' && !pile.contains(e.relatedTarget)) setOpen(pile.closest(ROOT), 'false')
})

// From the keyboard: a row reached with Tab lays the pile out, and leaving it
// folds it back. `:focus-visible` keeps a mouse click from doing the same — a
// clicked row keeps focus, and the pile would stay open after the pick.
document.addEventListener('focusin', (e) => {
    const row = e.target.closest?.('[data-queue-pick]')
    if (!row || !row.matches(':focus-visible')) return
    const root = row.closest(ROOT)
    if (root?.querySelector('[data-queue-pile]')?.dataset.open === 'false') setOpen(root, 'focus')
})

document.addEventListener('focusout', (e) => {
    const pile = e.target.closest?.('[data-queue-pile]')
    if (pile && pile.dataset.open === 'focus' && !pile.contains(e.relatedTarget)) setOpen(pile.closest(ROOT), 'false')
})

export function init() {
    document.querySelectorAll(ROOT).forEach((root) => {
        if (initialized.has(root)) return
        initialized.add(root)

        drawControls(root, currentOf(root))
        drawPile(root)
    })
}
