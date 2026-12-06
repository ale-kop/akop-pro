/*------------------------------------------------
    Inline message bar — success/warning/etc. feedback for actions taken
    inside a modal or a side panel.

    #toast-container sits behind the <dialog> backdrop and the side panel's
    overlay, so a Toast fired while either is open is never actually seen.
    Every modal/panel content partial starts with `<x-dialog-header>`,
    which stays visible above
    the scrollable body. `showInline()` inserts the bar right after that
    header — still visible no matter how far the body scrolls — and returns
    `true` when it did so the caller can skip the (invisible) toast. Returns
    `false` when neither is open, so the caller falls back to Toast as usual.

    `#focus-modal` has no header to sit under: what it holds is one flow, and
    its root is the updatable slot the poll replaces every three seconds. So the
    bar goes in ahead of that root, outside the slot, and sticks to the top of
    the dialog's own scroll — a message placed inside the flow would be wiped
    by the next poll before anybody read it.
-------------------------------------------------*/

// The tones are the toast's, read off its template: one palette for both
// bars. This file used to keep its own copy, which had drifted to `text-good`
// on `bg-good-soft` — the pairing frontend.md calls out as too faint for a
// sentence, and the reason the `-ink` colours the toast uses exist.
export function toneClasses(type) {
    const template = document.getElementById('toast-template')
    if (!template) return []

    const key = 'tone' + (type || 'success').replace(/^./, (c) => c.toUpperCase())

    return (template.dataset[key] || template.dataset.toneSuccess || '').split(' ').filter(Boolean)
}

function activeContainer() {
    const modal = document.getElementById('main-modal')
    if (modal?.open) return modal.querySelector('[data-content]')

    const focus = document.getElementById('focus-modal')
    if (focus?.open) return focus.querySelector('[data-content]')

    const panel = document.getElementById('side-panel')
    if (panel && !panel.classList.contains('translate-x-full')) return panel.querySelector('[data-panel-content]')

    return null
}

export function showInline(params) {
    if (!params.content && !params.title) return false

    const container = activeContainer()
    const header = container?.firstElementChild
    if (!header) return false

    container.querySelector(':scope > [data-ak-message-bar]')?.remove()

    const bar = document.createElement('div')
    bar.setAttribute('data-ak-message-bar', '')
    bar.className = 'flex items-center justify-between gap-3 border-b px-5 py-2.5 text-sm'
    bar.classList.add(...toneClasses(params.type))

    const text = document.createElement('span')
    text.textContent = params.content || params.title
    bar.appendChild(text)

    const close = document.createElement('button')
    close.type = 'button'
    close.className = 'shrink-0 text-base leading-none opacity-60 transition-opacity hover:opacity-100'
    close.setAttribute('aria-label', 'Fechar')
    close.textContent = '×'
    close.addEventListener('click', () => bar.remove())
    bar.appendChild(close)

    if (container.closest('#focus-modal')) {
        bar.classList.add('sticky', 'top-0', 'z-10')
        container.prepend(bar)
    } else {
        header.insertAdjacentElement('afterend', bar)
    }
    setTimeout(() => bar.remove(), 5000)

    return true
}
