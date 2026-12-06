import * as ajaxModule from './ajax'
import {updateSlots} from './ajax-slot'

/*
 * The customer palette (x-customers.palette): the customer list as a command
 * palette, in #customer-palette on any screen and inline on /customers.
 *
 * Typing searches on the server, which redraws the list slot — the same
 * search, and the same cap, the list always had (CustomerList says why it is
 * not a filter in the browser). The arrows move a highlight (`aria-selected`)
 * that the input names as its active descendant, the pane beside the list
 * previews the highlighted customer, and Enter opens it the way a click does:
 * each row is an x-customers.link, so side-panel.js opens the customer — and
 * closes the palette's dialog on the way, as it does for any opener inside a
 * dialog.
 *
 * Opened by `data-ak-customer-palette-open` (the menu's "Clientes", whose
 * value is the dialog's content) and by ⌘K / Ctrl+K anywhere. On /customers
 * both just focus the palette that is already the page.
 */

const DIALOG_ID = 'customer-palette'

// A name is a few letters: long enough to not ask the server on every one of
// them, short enough to read as the list keeping up.
const SEARCH_DEBOUNCE_MS = 200

// The arrows cross rows faster than anybody reads a preview. A preview already
// fetched is drawn at once; a new one waits for the highlight to settle.
const PREVIEW_DELAY_MS = 120

const states = new WeakMap()

function stateOf(root) {
    if (!states.has(root)) {
        states.set(root, {
            latest: 0,
            drawnFor: query(root),
            searchTimer: 0,
            previewTimer: 0,
            previewRequest: 0,
            previews: new Map(),
            pointer: null,
        })
    }

    return states.get(root)
}

const roots = () => [...document.querySelectorAll('[data-ak-customer-palette]')]
const inlineRoot = () => roots().find((root) => !root.closest('dialog'))
const inputOf = (root) => root.querySelector('[data-palette-input]')
const optionsOf = (root) => [...root.querySelectorAll('[data-palette-option]')]
const selectedOf = (root) => root.querySelector('[data-palette-option][aria-selected="true"]')

/** What is in the fields, as the list's own `filter[…]` query. */
function query(root) {
    const params = new URLSearchParams()
    const form = root.querySelector('[data-palette-form]')

    if (form) {
        for (const [key, value] of new FormData(form)) {
            if (key.startsWith('filter') && value !== '') params.append(key, value)
        }
    }

    return params.toString()
}

/** Whether the list on screen now answers what is in the fields. */
async function refresh(root, {keep = false} = {}) {
    const state = stateOf(root)
    clearTimeout(state.searchTimer)

    const term = query(root)
    const request = ++state.latest

    try {
        const response = await ajaxModule.init('GET', root.dataset.akCustomerPalette + (term ? '?' + term : ''))
        const data = await response.json()

        // Answers can arrive out of order, and Enter opens what is on screen —
        // so only the newest request may draw the list.
        if (request !== state.latest) return

        const kept = keep ? selectedOf(root)?.id : null

        updateSlots(data)
        state.drawnFor = term

        if (!keep) root.querySelector('[data-palette-scroll]')?.scrollTo?.({top: 0})

        const again = kept ? optionsOf(root).find((option) => option.id === kept) : null
        select(root, again ?? optionsOf(root)[0] ?? null, {scroll: !!again})

        return true
    } catch (error) {
        // A failed search leaves the list it had: the next keystroke retries,
        // and a dialog over the palette would be worse than a stale row. A
        // session that ended is the exception — no keystroke will fix it, and
        // the list would go on not answering with nothing to say why.
        if (error.response?.status === 401) {
            ajaxModule.reportLoadFailure(error)
            return false
        }

        console.error('Customer search failed:', error)
    }

    return false
}

function select(root, option, {scroll = true} = {}) {
    optionsOf(root).forEach((el) => el.setAttribute('aria-selected', el === option ? 'true' : 'false'))

    const input = inputOf(root)
    if (option) {
        input?.setAttribute('aria-activedescendant', option.id)
        // `nearest`, and the scroll container's `scroll-pt-*` keeps the row
        // clear of the sticky letter above it.
        if (scroll) option.scrollIntoView?.({block: 'nearest'})
    } else {
        input?.removeAttribute('aria-activedescendant')
    }

    schedulePreview(root, option)
}

function move(root, step) {
    const all = optionsOf(root)
    if (!all.length) return

    const index = all.indexOf(selectedOf(root))
    const next = index < 0 ? 0 : Math.min(all.length - 1, Math.max(0, index + step))

    select(root, all[next])
}

async function choose(root) {
    // Enter opens the row on screen, so the screen has to answer what is in
    // the box: typing a name and pressing Enter inside the debounce would
    // otherwise open whoever the previous search had put first.
    if (query(root) !== stateOf(root).drawnFor && !(await refresh(root))) return

    selectedOf(root)?.click()
}

function schedulePreview(root, option) {
    const state = stateOf(root)
    clearTimeout(state.previewTimer)

    // Below `sm` there is no pane, and nothing to fetch for it. Nor under a
    // customer's panel, which is how /customers/{id} arrives: the list is
    // covered until the panel closes, and closing redraws it anyway.
    const pane = root.querySelector('[data-palette-preview]')
    if (!pane || getComputedStyle(pane).display === 'none') return
    if (!root.closest('dialog') && window.SidePanel?.isOpen()) return

    const url = option?.dataset.previewUrl
    const delay = url && !state.previews.has(url) ? PREVIEW_DELAY_MS : 0

    state.previewTimer = setTimeout(() => showPreview(root, pane, option), delay)
}

async function showPreview(root, pane, option) {
    const state = stateOf(root)
    const request = ++state.previewRequest

    // A colleague thread draws its own pane: the preview route is the
    // customer's contact and deals, which a thread does not have.
    const own = option?.querySelector('template[data-palette-preview-inline]')
    const url = option?.dataset.previewUrl

    if (own || !url) {
        paint(pane, own ?? root.querySelector('template[data-palette-preview-empty]'))
        return
    }

    let html = state.previews.get(url)

    if (html === undefined) {
        pane.dataset.loading = 'true'

        try {
            html = await ajaxModule.loadContent(url)
            state.previews.set(url, html)
        } catch (error) {
            if (error.response?.status === 401) return ajaxModule.reportLoadFailure(error)

            html = null
        }
    }

    // The highlight moved on while this was loading.
    if (request !== state.previewRequest) return

    pane.dataset.loading = 'false'

    if (html === null) {
        paint(pane, root.querySelector('template[data-palette-preview-failed]'))
        return
    }

    // HTML on purpose — a rendered Blade view, as in the modal and the panel.
    pane.innerHTML = html
    pane.scrollTop = 0
}

function paint(pane, template) {
    pane.dataset.loading = 'false'
    pane.replaceChildren(template ? template.content.cloneNode(true) : '')
}

function focusInput(root) {
    const input = inputOf(root)
    input?.focus()
    input?.select()
}

function bind(root) {
    const input = inputOf(root)
    const state = stateOf(root)

    root.querySelector('[data-palette-form]')?.addEventListener('submit', (e) => e.preventDefault())

    input?.addEventListener('input', () => {
        clearTimeout(state.searchTimer)
        state.searchTimer = setTimeout(() => refresh(root), SEARCH_DEBOUNCE_MS)
    })

    input?.addEventListener('keydown', (e) => {
        if (e.isComposing) return

        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault()
            move(root, e.key === 'ArrowDown' ? 1 : -1)
        } else if (e.key === 'Enter') {
            e.preventDefault()
            choose(root)
        }
    })

    root.querySelector('[data-palette-stage]')?.addEventListener('change', () => refresh(root))

    // The mouse highlights what it is over — but only when it moves. A list
    // scrolled by the arrows slides rows under a still pointer, and browsers
    // report that as a move; taken at its word, the highlight would jump from
    // the row the keyboard picked to whatever happens to be under the mouse.
    root.querySelector('[data-palette-scroll]')?.addEventListener('mousemove', (e) => {
        if (state.pointer && state.pointer.x === e.clientX && state.pointer.y === e.clientY) return
        state.pointer = {x: e.clientX, y: e.clientY}

        const option = e.target.closest('[data-palette-option]')
        if (option && option.getAttribute('aria-selected') !== 'true') select(root, option, {scroll: false})
    })

    select(root, optionsOf(root)[0] ?? null, {scroll: false})

    // Just injected into the dialog, where nothing is focused yet. On the page,
    // only where there is a keyboard to type with — a phone would open its own
    // over the list — and not under a customer's panel, which has the focus.
    if (root.closest('dialog')) focusInput(root)
    else if (!window.SidePanel?.isOpen() && window.matchMedia?.('(pointer: fine)').matches) focusInput(root)
}

function open(opener) {
    try { opener.closest('[popover]')?.hidePopover() } catch { /* not open */ }

    const inline = inlineRoot()
    if (inline) {
        if (window.SidePanel?.isOpen()) window.SidePanel.close()
        focusInput(inline)
        return
    }

    const dialog = document.getElementById(DIALOG_ID)
    const loaded = dialog?.open && dialog.dataset.state !== 'closing' && dialog.querySelector('[data-ak-customer-palette]')
    if (loaded) {
        focusInput(loaded)
        return
    }

    window.Modal?.loadFromURLAndOpen(DIALOG_ID, opener.dataset.akCustomerPaletteOpen)
}

document.addEventListener('click', (e) => {
    const opener = e.target.closest?.('[data-ak-customer-palette-open]')

    // A modified click on the menu item asks for /customers in a new tab.
    if (!opener || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return

    e.preventDefault()
    open(opener)
})

// A click on the backdrop lands on the <dialog> itself — its content fills it
// edge to edge — and a palette is put away by clicking past it.
document.addEventListener('click', (e) => {
    if (e.target instanceof HTMLDialogElement && e.target.id === DIALOG_ID) window.Modal?.close(DIALOG_ID)
})

document.addEventListener('keydown', (e) => {
    if (!(e.metaKey || e.ctrlKey) || e.altKey || e.shiftKey || e.key?.toLowerCase() !== 'k') return

    const opener = document.querySelector('[data-ak-customer-palette-open]')
    if (!opener) return

    e.preventDefault()
    open(opener)
})

// The panel may have renamed somebody or changed a deal. The palette on
// /customers stayed on screen under it, so it asks for its list again, keeping
// the row that was highlighted, and takes the typing back. The dialog was
// closed on the way in and is drawn fresh on its next opening.
document.addEventListener('ak:panel-closed', () => {
    const root = inlineRoot()
    if (!root) return

    stateOf(root).previews.clear()
    refresh(root, {keep: true})

    if (window.matchMedia?.('(pointer: fine)').matches) focusInput(root)
})

const initialized = new WeakSet()

export function init() {
    roots().forEach((root) => {
        if (initialized.has(root)) return
        initialized.add(root)

        bind(root)
    })
}
