// marketing-nav.js
// The landing page's public header: transparent (white text) over the hero and,
// once scrolled, it gains a slightly translucent white background with dark text.
// It only toggles the data-scrolled attribute on the header; all the visuals come
// from Tailwind variants (data-[scrolled=true]:... and
// group-data-[scrolled=true]/nav:...).
let bound = false

function apply() {
    const header = document.querySelector('[data-ak-marketing-nav]')
    if (!header) return
    header.dataset.scrolled = window.scrollY > 8 ? 'true' : 'false'
}

export function init() {
    apply()
    if (bound) return
    bound = true
    window.addEventListener('scroll', apply, { passive: true })
}
