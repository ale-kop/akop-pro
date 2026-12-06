// Generic side panel — single instance, content loaded via AJAX on open, cleared on close.
//
// Open:  <button data-ak-panel-open data-ak-panel-url="/url">
//        + data-ak-panel-size="wide"   3/4 of the screen from `md`, all of it
//                                      below (the widths are in layout)
//        + data-ak-panel-href="/addr"  the address the panel stands for: in the
//                                      bar while it is open, so Back closes it,
//                                      Forward reopens it and a reload or a
//                                      copied link comes back to it
//                                      (x-customers.link)
// Close: <button data-ak-panel-close>, the overlay, Esc, or Back when it has an address
//
// An opener inside a <dialog> closes that dialog first — the panel opens under
// the top layer and would otherwise sit behind it. A modified click on an
// opener that is a link is left to the browser: the person asked for a tab.
//
// A page can also arrive with the panel open and filled by the server (the
// layout's `panel` slot — what `/customers/{id}` is). `data-closes-to` on the
// panel is then the address the bar goes to when it is closed.
//
// Closing fires `ak:panel-closed` on the document, for whatever on the page
// under the panel shows what the panel may have changed — the customer
// palette on /customers redraws its list from it.
//
// The server endpoint must return JSON: { "content": "<html string>" }
// After injection, initAllModules() is called to re-initialize JS in the new
// content, and focus moves to its `[data-panel-scroll]` when it has one, so
// the keyboard scrolls what is in the panel and Esc reaches it.
//
// The content's wrapper, `[data-panel-content]`, is the container
// `@container/panel`: what is inside lays itself out by the panel's width
// (`@4xl/panel:`), header and body alike, rather than by the window's.
//
// While the overlay is up, what it covers is `inert` (`[data-under-panel]`:
// the header band and the page): Tab stays in the panel instead of walking
// into a page nobody can see or click.
//
// Also exposed as the global singleton `SidePanel` (same pattern as Modal/Toast) so other
// modules can close it by intent — never by simulating a click on the overlay element.

import {loadContent, reportLoadFailure} from './ajax'

const panel   = () => document.getElementById('side-panel')
const overlay = () => document.getElementById('side-panel-overlay')

// Bumped on every open and close, so only the answer to the latest open may
// fill the panel. Without it, opening a second row before the first had loaded
// appended both, and an answer that arrived after closing filled a closed panel.
let request = 0

// What had focus before the panel opened, to give it back on close.
let returnFocus = null

// The address of the panel on screen, without its #fragment — for telling a
// Back that leaves the panel from a jump to an anchor inside it.
let address = null
const withoutHash = (url) => url.split('#')[0]

const modified = (e) => e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey

function open(url, options = {}, {fromHistory = false} = {}) {
    const p = panel()
    const o = overlay()
    if (!p) return

    if (!isOpen()) returnFocus = document.activeElement

    clear(p)

    // Set on every open and left alone on close, so the panel keeps its
    // width while it slides out.
    p.dataset.size = options.akPanelSize ?? 'default'

    p.classList.remove('translate-x-full')
    if (options.akPanelOverlay !== 'false') {
        o?.classList.remove('opacity-0', 'pointer-events-none')
        cover(true)
    }

    // One entry for the panel however many customers it shows in a row:
    // Back leaves the panel, it does not walk through everybody opened in it.
    if (options.akPanelHref && !fromHistory) {
        const state = {akPanel: {url, size: options.akPanelSize ?? null}}

        if (history.state?.akPanel) history.replaceState(state, '', options.akPanelHref)
        else history.pushState(state, '', options.akPanelHref)
    }

    address = options.akPanelHref ? withoutHash(location.href) : null

    if (url) fetchContent(p, url)
}

function close({fromHistory = false} = {}) {
    const p = panel()
    const o = overlay()
    if (!p) return

    // A panel that put its address in the bar closes by going back from it, so
    // the × and Back are one act and the bar ends on the page underneath. The
    // popstate listener below does the closing.
    if (!fromHistory && isOpen() && history.state?.akPanel) {
        history.back()
        return
    }

    const wasOpen = isOpen()

    p.classList.add('translate-x-full')
    o?.classList.add('opacity-0', 'pointer-events-none')
    cover(false)
    address = null

    clear(p)

    // Arrived with the panel open: its address was the page's own, and the
    // page under it is somewhere else.
    if (p.dataset.closesTo) {
        history.replaceState(null, '', p.dataset.closesTo)
        delete p.dataset.closesTo
    }

    if (!wasOpen) return

    if (returnFocus?.isConnected) returnFocus.focus({preventScroll: true})
    returnFocus = null

    document.dispatchEvent(new CustomEvent('ak:panel-closed'))
}

function cover(covered) {
    document.querySelectorAll('[data-under-panel]').forEach((el) => {
        el.toggleAttribute('inert', covered)
    })
}

function isOpen() {
    const p = panel()

    return !!p && !p.classList.contains('translate-x-full')
}

// Remove injected content — restores the loading placeholder
function clear(p) {
    request++
    p.querySelector('[data-panel-content]')?.remove()
    p.querySelector('[data-panel-placeholder]')?.classList.remove('hidden')
}

async function fetchContent(p, url) {
    const mine = request

    try {
        const content = await loadContent(url)
        if (mine !== request) return

        const wrapper = document.createElement('div')
        wrapper.setAttribute('data-panel-content', '')
        wrapper.className = '@container/panel flex flex-col h-full'
        wrapper.innerHTML = content

        p.querySelector('[data-panel-placeholder]')?.classList.add('hidden')
        p.appendChild(wrapper)

        window.initAllModules?.()
        focusContent(wrapper)
    } catch (error) {
        if (mine !== request) return

        // It used to close in silence — or, on a refused permission or an
        // expired session, not even that: the answer was read as JSON with no
        // `content` and the panel stayed open on its loading dots for good.
        close()
        await reportLoadFailure(error)
    }
}

// Not while a modal dialog is still open — the palette a row was picked from
// is mid-way through its closing animation. Everything outside an open modal
// is inert, so the focus would be refused, and the dialog's own close would
// then hand it back to whatever had it before the palette opened.
function focusContent(within) {
    const target = within.querySelector('[data-panel-scroll]')
    if (!target) return

    const focus = () => target.isConnected && target.focus({preventScroll: true})
    const modal = document.querySelector('dialog[open]')

    if (modal) modal.addEventListener('close', focus, {once: true})
    else focus()
}

// Listener at module level — init() is a no-op so multiple initAllModules() calls are safe
document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-ak-panel-open]')
    if (opener) {
        if (modified(e) && opener.matches('a[href]')) return

        e.preventDefault()

        const dialog = opener.closest('dialog')
        if (dialog?.open) window.Modal?.close(dialog.id)

        open(opener.dataset.akPanelUrl ?? null, opener.dataset)
        return
    }

    if (e.target.closest('[data-ak-panel-close]')) {
        e.preventDefault()
        close()
    }
})

// Esc closes the panel — unless something in front of it or inside it is the
// one being dismissed: a dialog over it (modal.js answers its own Esc), a
// menu (the browser's), or a field, where Esc means "drop what I typed" to
// inline-edit and nothing at all to a half-written note.
document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape' || e.defaultPrevented || !isOpen()) return
    if (document.querySelector('dialog[open]')) return
    if (e.target.closest?.('input, textarea, select, [contenteditable]')) return

    try {
        if (document.querySelector(':popover-open')) return
    } catch { /* a browser without popovers has none open */ }

    e.preventDefault()
    close()
})

// Back and Forward through a panel's address: an entry the panel pushed
// reopens it, and any other entry closes it — except an entry at the panel's
// own address. A jump to an `#anchor` adds one of those, with no state, and
// fires popstate like a Back would; read as one, it would close the panel the
// person was reading.
window.addEventListener('popstate', (e) => {
    const entry = e.state?.akPanel

    if (entry) open(entry.url, {akPanelSize: entry.size ?? undefined}, {fromHistory: true})
    else if (isOpen() && withoutHash(location.href) !== address) close({fromHistory: true})
})

// A panel the server drew open. Its entry is the page's own — a reload of a
// panel this module pushed keeps the pushed state, and closing would then go
// back to whatever page preceded the reload — so the state is reset to the
// page's, and closing goes to `data-closes-to` instead.
function arrive() {
    const p = panel()
    if (!p || !isOpen()) return

    if (history.state?.akPanel) history.replaceState(null, '', location.href)
    address = withoutHash(location.href)
    focusContent(p)
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', arrive, {once: true})
} else {
    queueMicrotask(arrive)
}

export function init() {}

export default window.SidePanel = {open, close, isOpen}
