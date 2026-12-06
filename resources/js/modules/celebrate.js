/*------------------------------------------------
    A small burst of confetti where something was finished

    `celebrate(x, y)` throws a handful of coloured bits out of one point and
    lets them fall and fade within ~70px of it — the size of a fingertip's
    neighbourhood, not the screen. `celebrateAt(event, element)` aims it at the
    click, or at the element's centre when the "click" came from the keyboard
    (which has no pointer position).

    The bits live in a `popover="manual"` element, which puts them in the top
    layer: a burst from the modal's "Concluir" would otherwise be drawn under
    the <dialog>, which is in the top layer itself. Opened after the dialog, it
    sits above it.

    Everything is inline style and the Web Animations API: each bit's colour,
    size and path are numbers chosen at run time, and a class name built here
    would be purged from the stylesheet (frontend.md). The colours are the
    palette's own tokens, through `var()`.

    Nothing at all for whoever asked the system for less motion.
-------------------------------------------------*/

const COLORS = [
    'var(--color-accent)',
    'var(--color-good)',
    'var(--color-hot)',
    'var(--color-m-violet)',
    'var(--color-m-amber)',
    'var(--color-bad)',
    'var(--color-m-lilac)',
]

export const PIECES = 26
const REACH = 70
const LIFETIME_MS = 1100

const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true

export function celebrate(x, y) {
    if (reducedMotion()) return null

    const host = document.createElement('div')
    host.setAttribute('data-ak-celebration', '')
    host.setAttribute('aria-hidden', 'true')
    host.setAttribute('popover', 'manual')
    // The UA's popover box (centred, bordered, opaque, scrolling) undone, and
    // a zero-size point left where the click was.
    host.style.cssText = `inset:auto;position:fixed;left:${x}px;top:${y}px;width:0;height:0;margin:0;padding:0;border:0;background:transparent;overflow:visible;pointer-events:none;`

    document.body.appendChild(host)
    host.showPopover?.()

    for (let i = 0; i < PIECES; i++) {
        const piece = document.createElement('span')
        const round = Math.random() < 0.35
        const width = 4 + Math.random() * 4
        const height = round ? width : width * 0.45

        piece.style.cssText = `position:absolute;left:0;top:0;width:${width}px;height:${height}px;margin:${-height / 2}px 0 0 ${-width / 2}px;border-radius:${round ? '50%' : '1px'};background:${COLORS[i % COLORS.length]};`
        host.appendChild(piece)

        // Spread evenly round the circle, a little jitter, thrown slightly up.
        const angle = (Math.PI * 2 * i) / PIECES + (Math.random() - 0.5) * 0.5
        const distance = REACH * (0.45 + Math.random() * 0.55)
        const dx = Math.cos(angle) * distance
        const dy = Math.sin(angle) * distance - 18
        const spin = (Math.random() - 0.5) * 720

        piece.animate?.([
            {transform: 'translate(0, 0) scale(.6) rotate(0deg)', opacity: 1},
            {transform: `translate(${dx}px, ${dy}px) scale(1) rotate(${spin * 0.7}deg)`, opacity: 1, offset: 0.55},
            {transform: `translate(${dx * 1.08}px, ${dy + 26}px) scale(.9) rotate(${spin}deg)`, opacity: 0},
        ], {duration: 650 + Math.random() * 350, easing: 'cubic-bezier(.2,.75,.3,1)', fill: 'forwards'})
    }

    setTimeout(() => host.remove(), LIFETIME_MS)

    return host
}

export function celebrateAt(event, element) {
    // A keyboard press reports 0,0 (and `detail` 0): aim at the control.
    if (event?.detail === 0 || (!event?.clientX && !event?.clientY)) {
        const box = element.getBoundingClientRect()

        return celebrate(box.left + box.width / 2, box.top + box.height / 2)
    }

    return celebrate(event.clientX, event.clientY)
}
