import { beforeEach, describe, expect, it, vi } from 'vitest'

/*
 * The WhatsApp setup opens by itself on a person's first visit to their home:
 * the server marks the card's button with `data-ak-modal-autoopen` on that one
 * render, and `modal.js` opens it as the page arrives. Once per page load — a
 * later `initAllModules()` (every slot re-render runs one) must not reopen it.
 */
describe('a modal that opens by itself', () => {
    const page = (autoOpen) => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">'
        document.body.innerHTML = `
            <dialog id="focus-modal"><div data-loading></div><div data-content></div></dialog>
            <button type="button" data-ak-modal-open="focus-modal" data-ak-modal-url="/setup"
                ${autoOpen ? 'data-ak-modal-autoopen="data-ak-modal-autoopen"' : ''}>Continuar</button>`
    }

    const arrive = async () => {
        vi.resetModules()
        await import('../../resources/js/modules/modal.js')
        await new Promise((resolve) => setTimeout(resolve, 0))
    }

    beforeEach(() => {
        HTMLDialogElement.prototype.showModal ??= function () { this.open = true }
        window.initAllModules = vi.fn()
        globalThis.fetch = vi.fn(() => Promise.resolve(new Response(
            JSON.stringify({ content: '<p>o fluxo</p>' }),
            { status: 200, headers: { 'Content-Type': 'application/json' } },
        )))
    })

    it('opens the marked trigger as the page arrives', async () => {
        page(true)
        await arrive()

        expect(fetch).toHaveBeenCalledWith('/setup', expect.anything())
        expect(document.querySelector('#focus-modal [data-content]').innerHTML).toBe('<p>o fluxo</p>')
    })

    it('leaves an unmarked trigger alone', async () => {
        page(false)
        await arrive()

        expect(fetch).not.toHaveBeenCalled()
    })
})
