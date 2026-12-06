import { beforeEach, describe, expect, it, vi } from 'vitest'
import '../../resources/js/modules/copy-text.js'

/*
 * The linked-device code is copied from a phone, where picking eight boxes out
 * by hand is the difficulty. The letters themselves are a trigger, so the
 * feedback has to land somewhere other than the trigger — and inside the
 * setup's dialog, where the toast is behind the backdrop.
 */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0))

const toastTemplate = `
    <div id="toast-container">
        <div id="toast-template" class="hidden" data-tone-success="bg-good-soft" data-tone-warning="bg-hot-soft" data-tone-info="bg-accent-soft">
            <span data-icon-success></span><span data-icon-warning></span><span data-icon-error></span><span data-icon-info></span>
            <span data-slot="title"></span><span data-slot="content"></span>
            <button type="button"></button>
            <div data-timer></div>
        </div>
    </div>`

describe('copying with a message', () => {
    let writeText

    beforeEach(() => {
        writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })

        document.body.innerHTML = `${toastTemplate}
            <dialog id="focus-modal"><div data-content>
                <div id="slot">
                    <div id="code" data-ak-copy-text="ABCD2345" data-ak-copy-message="Código copiado. Cole no WhatsApp"><span>A</span><span>B</span></div>
                    <button id="plain" data-ak-copy-text="https://x"><span data-label>Copiar</span></button>
                </div>
            </div></dialog>`
    })

    it('copies the code when the letters are tapped and leaves them in place', async () => {
        document.querySelector('#code span').click()
        await settle()

        expect(writeText).toHaveBeenCalledWith('ABCD2345')
        expect(document.querySelectorAll('#code span')).toHaveLength(2)
    })

    it('says so above the flow, outside the slot the poll replaces', async () => {
        document.getElementById('focus-modal').setAttribute('open', '')

        document.getElementById('code').click()
        await settle()

        const bar = document.querySelector('#focus-modal [data-content] > [data-ak-message-bar]')
        expect(bar).not.toBeNull()
        expect(bar.textContent).toContain('Código copiado. Cole no WhatsApp')
        expect(bar.nextElementSibling.id).toBe('slot')
    })

    it('falls back to the toast with no dialog open', async () => {
        document.getElementById('code').click()
        await settle()

        const toast = document.querySelector('#toast-container > :not(#toast-template)')
        expect(toast?.querySelector('[data-slot="content"]').textContent).toBe('Código copiado. Cole no WhatsApp')
    })

    it('does not claim a copy that failed', async () => {
        writeText.mockRejectedValue(new Error('denied'))
        document.execCommand = vi.fn().mockReturnValue(false)

        document.getElementById('code').click()
        await settle()

        const toast = document.querySelector('#toast-container > :not(#toast-template)')
        expect(toast.querySelector('[data-slot="content"]').textContent).toBe('Não foi possível copiar. Copie manualmente.')
    })

    it('still flashes the label on a trigger without a message', async () => {
        document.getElementById('plain').click()
        await settle()

        expect(document.querySelector('#plain [data-label]').textContent).toBe('Copiado!')
    })
})
