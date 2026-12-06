// The x-forms.dropdown placement, the header menu's filter and the background
// picker. #app-header is a fixed, transparent band and nothing in it reacts to
// scroll: Menu, the brand mark and the account sit in one grid for the life of
// the page. The background color (wash) picker is persisted in the browser.
//
// Every popover in the app is a native `popover` — the header's menu and
// account panels as much as x-forms.dropdown. Opening, closing on an outside
// click or Escape, keeping one open at a time and `aria-expanded` on the
// triggers are the browser's. This file used to carry its own copy of all four
// for the header (`data-ak-pop`), which also meant a second copy for anything
// else that wanted a menu.
//
// This file used to also glide the brand mark from the band down into the
// breadcrumb row on scroll, and pad that row so its trail never ran under the
// notifications cluster. Both existed because the row slid up underneath this
// band; it is now a fixed band of its own below, so neither has anything left
// to solve.

let bound = false

/* ------------------------- x-forms.dropdown -------------------------- */
// A dropdown's panel is a native `popover`: the browser draws it in the top
// layer (so no ancestor's overflow clips it) and closes it on an outside click
// or Escape, but positions it against the viewport. This puts it under its
// trigger, lined up by `data-align`.
//
// `beforetoggle` does not bubble, hence the capturing listener on the document.
// It lives here, at module level, so it survives a slot being re-rendered and
// works on any page.
const DROPDOWN_GAP = 6
const VIEWPORT_MARGIN = 8

document.addEventListener('beforetoggle', (e) => {
    const panel = e.target
    if (e.newState !== 'open' || !panel.matches?.('[data-ak-dropdown]')) return

    const trigger = document.querySelector(`[popovertarget="${panel.id}"]`)
    if (!trigger) return

    const rect = trigger.getBoundingClientRect()
    // Still `display: none` here, so the box has no size yet — the computed
    // width is the one the `w-*` class declared.
    const width = parseFloat(getComputedStyle(panel).width) || 0
    const left = panel.dataset.align === 'end' ? rect.right - width : rect.left

    panel.style.top = `${rect.bottom + DROPDOWN_GAP}px`
    panel.style.left = `${Math.max(VIEWPORT_MARGIN, Math.min(left, window.innerWidth - width - VIEWPORT_MARGIN))}px`
}, true)

// Picking a row closes the menu. The browser only light-dismisses on a click
// *outside* the popover, so a row that keeps the page — a "Nesta página" link,
// an AJAX action, the label that opens a file picker — would otherwise leave
// the menu standing over what it just did. Deferred so the row's own default
// action (following the link, opening the picker) runs first.
document.addEventListener('click', (e) => {
    const row = e.target.closest('[data-ak-dropdown] :is(a, button, label)')
    if (!row) return

    const panel = row.closest('[data-ak-dropdown]')
    setTimeout(() => { if (panel.matches(':popover-open')) panel.hidePopover() })
})

// Filters the menu popover's tile grid by the same nav labels it already
// renders — there is no site-wide search index behind it, just this list.
function initMenuFilter() {
    const input = document.querySelector('[data-menu-filter]')
    const grid = document.querySelector('[data-menu-grid]')
    const empty = document.querySelector('[data-menu-empty]')
    if (!input || !grid) return

    input.addEventListener('input', () => {
        const term = input.value.trim().toLowerCase()
        let visible = 0
        grid.querySelectorAll('[data-menu-item]').forEach((item) => {
            const match = item.dataset.menuLabel.includes(term)
            item.classList.toggle('hidden', !match)
            if (match) visible += 1
        })
        empty?.classList.toggle('hidden', visible > 0)
    })
}

/* ------------------------- background wash -------------------------- */
// --wash is a background-image layer: always a two-color gradient
// (`linear-gradient(...)`), never a solid color — a bare color in the middle of
// the background stack invalidates the whole declaration and wipes the body's
// background.
const WASH_KEY = 'akop.wash'
const NO_WASH = 'linear-gradient(transparent, transparent)'

function applyWash(gradient) {
    document.documentElement.style.setProperty('--wash', gradient || NO_WASH)
}

// Older versions saved a color (`rgba(...)`/`transparent`); discard it.
function savedWash() {
    const saved = localStorage.getItem(WASH_KEY)
    if (saved && saved.startsWith('linear-gradient')) return saved
    if (saved) localStorage.removeItem(WASH_KEY)
    return null
}

function initWash() {
    const row = document.getElementById('wash-swatch-row')
    const saved = savedWash()
    if (saved) applyWash(saved)
    if (!row) return

    // marks the saved swatch
    row.querySelectorAll('[data-wash]').forEach((sw) => {
        sw.dataset.selected = sw.dataset.wash === (saved ?? NO_WASH) ? 'true' : 'false'
    })

    row.addEventListener('click', (e) => {
        const sw = e.target.closest('[data-wash]')
        if (!sw) return
        e.stopPropagation()
        const gradient = sw.dataset.wash
        applyWash(gradient)
        localStorage.setItem(WASH_KEY, gradient)
        row.querySelectorAll('[data-wash]').forEach((s) => { s.dataset.selected = s === sw ? 'true' : 'false' })
    })
}

export function init() {
    // The wash applies early (including when there is no header, e.g. auth screens)
    const early = savedWash()
    if (early) applyWash(early)

    const header = document.getElementById('app-header')
    if (!header || bound) return
    bound = true

    initWash()
    initMenuFilter()
}
