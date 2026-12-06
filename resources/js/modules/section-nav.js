/*------------------------------------------------
    "Nesta página" — the section nav of a customer's panel

    Two navs over one set of sections: the rail beside the content
    (`data-ak-section-nav`, x-customers.section-nav-desktop) and the pill in
    the panel's header where the panel is too narrow for it
    (x-customers.section-nav-mobile). Both are `[data-section-link]`s.

    They belong to a root — the panel's `[data-panel-content]`, which holds the
    header and the body, or, outside a panel, the page's `[data-page-scroll]`
    (the organization page) — and follow that root's scroll container: the
    panel's `[data-panel-scroll]`, or the page's scroll itself. The pill sits
    in the header, outside what scrolls, which is why the root and the scroll
    container are two things.

    Everything is kept per root rather than in module globals: the panel's
    content is replaced whole on every customer it shows, and a nav from the
    previous customer must not go on lighting up links in this one.
-------------------------------------------------*/

const scopes = new WeakMap()

function rootOf(el) {
    return el.closest('[data-panel-content]') ?? el.closest('[data-page-scroll]')
}

/** A root's scroll container, its links, and the sections they name. */
function scopeOf(root) {
    if (!scopes.has(root)) {
        const links = [...root.querySelectorAll('[data-section-link]')]

        scopes.set(root, {
            scroller: root.matches('[data-page-scroll]') ? root : root.querySelector('[data-panel-scroll]'),
            links,
            ids: new Set(links.map((link) => link.dataset.sectionLink)),
            current: null,
            manual: false,
            manualTimer: 0,
            ticking: false,
        })
    }

    return scopes.get(root)
}

// Looked up every time rather than kept: most sections are updatable slots,
// replaced whole when they change, and a kept element would be the old one.
function sectionsOf(root) {
    return [...scopeOf(root).ids].map((id) => document.getElementById(id)).filter(Boolean)
}

function setActive(root, id) {
    const scope = scopeOf(root)
    let label = null

    scope.links.forEach((link) => {
        const active = link.dataset.sectionLink === id
        link.dataset.active = active ? 'true' : 'false'
        if (active) label = link.textContent.trim()
    })

    if (label) {
        root.querySelectorAll('[data-current-section]').forEach((el) => {
            el.textContent = label
        })
    }

    scope.current = id
}

// Whichever section is actually under the probe line, read directly off the
// screen rather than compared against a fixed offset — a short customer (few
// deals, few tasks) can't scroll far enough to carry every middle section's
// top past a fixed line, which skipped straight from the first section to the
// last with nothing in between ever lighting up.
//
// The probe sits a few pixels under the top of the scroll container, and at
// the content's own left edge: the panel does not start at the window's left,
// and the window's middle can fall in the gap beside the rail.
function sectionAt(root) {
    const scope = scopeOf(root)
    const first = sectionsOf(root)[0]
    if (!first || !document.elementFromPoint) return null

    const x = first.getBoundingClientRect().left + 8
    const y = scope.scroller.getBoundingClientRect().top + 12

    let el = document.elementFromPoint(x, y)
    while (el && el !== scope.scroller) {
        if (scope.ids.has(el.id)) return el.id
        el = el.parentElement
    }

    // Null is the probe landing in the gap between two sections (flex `gap`
    // is nobody's box): nothing to report, so the previous one stays lit.
    return null
}

function update(root) {
    const scope = scopeOf(root)
    scope.ticking = false
    if (scope.manual) return

    const id = sectionAt(root) ?? scope.current ?? sectionsOf(root)[0]?.id
    if (id) setActive(root, id)
}

// A section near the end can be too short for the rest of the content to ever
// carry it up to the probe line, so the probe would keep naming the one above
// it. A click wins outright: the link lights up at once and the probe waits
// until the scroll it started is over — `scrollend`, or a timeout for the
// click that needed no scroll at all and never gets one.
function holdManual(root) {
    const scope = scopeOf(root)
    const release = () => {
        scope.manual = false
        clearTimeout(scope.manualTimer)
        scope.scroller.removeEventListener('scrollend', release)
    }

    release()
    scope.manual = true
    scope.scroller.addEventListener('scrollend', release)
    scope.manualTimer = setTimeout(release, 700)
}

// The flash on the heading confirms where a click landed, once the scroll
// has actually arrived — flashing mid-scroll would flash something not yet on
// screen. Same timeout, for the same click that scrolls nowhere.
function flash(target, scroller) {
    const title = target.querySelector('[data-section-title]')
    if (!title) return

    let fired = false
    const run = () => {
        if (fired) return
        fired = true

        title.classList.remove('animate-section-flash')
        void title.offsetWidth // restarts the animation if the same link is clicked again mid-flash
        title.classList.add('animate-section-flash')
    }

    scroller.addEventListener('scrollend', run, {once: true})
    setTimeout(run, 500)
}

// A section picked from either nav. Scrolled here rather than left to the
// `#anchor`: following the fragment would add a history entry per click — and
// in a panel that keeps its address in the bar, Back would walk the sections
// instead of closing it. The scroll container's own `scroll-smooth` (and
// `motion-reduce:scroll-auto`) decides how it moves.
document.addEventListener('click', (e) => {
    const link = e.target.closest('[data-section-link]')
    if (!link) return

    const root = rootOf(link)
    const scroller = root && scopeOf(root).scroller
    const target = scroller && document.getElementById(link.dataset.sectionLink)
    if (!target) return

    e.preventDefault()

    const margin = parseFloat(getComputedStyle(target).scrollMarginTop) || 0
    scroller.scrollTo({top: scroller.scrollTop + target.getBoundingClientRect().top - scroller.getBoundingClientRect().top - margin})

    setActive(root, target.id)
    holdManual(root)
    flash(target, scroller)
})

const initialized = new WeakSet()

export function init() {
    document.querySelectorAll('[data-ak-section-nav]').forEach((nav) => {
        if (initialized.has(nav)) return
        initialized.add(nav)

        const root = rootOf(nav)
        const scroller = root && scopeOf(root).scroller
        if (!scroller || !sectionsOf(root).length) return

        scroller.addEventListener('scroll', () => {
            const scope = scopeOf(root)
            if (!scope.ticking) {
                scope.ticking = true
                requestAnimationFrame(() => update(root))
            }
        }, {passive: true})

        update(root)
    })
}
