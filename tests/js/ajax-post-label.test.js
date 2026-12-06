import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../resources/js/modules/ajax.js', () => ({
    init: vi.fn(),
}))

import * as ajax from '../../resources/js/modules/ajax.js'
import { postData } from '../../resources/js/modules/ajax-post.js'

/*
 * A response naming a label (`messageLabel`) is said on the entry, after the
 * slot that carries the label is back — never also in the toast. With no
 * such label on the page, the toast says it as before.
 */
describe('ajax-post and a labelled answer', () => {
    const respond = (data) => ajax.init.mockResolvedValue({json: async () => data})

    const send = () => {
        const button = document.querySelector('[data-ak-ajax]')

        return postData(new MouseEvent('click'), button)
    }

    beforeEach(() => {
        vi.useFakeTimers()
        globalThis.Toast = {open: vi.fn()}
        globalThis.initAllModules = vi.fn()
        document.body.innerHTML = `
            <div id="toast-template" data-tone-success="bg-good-soft border-good-line text-good-ink"></div>
            <form id="f"></form>
            <div id="slot"><span data-ak-message-label="entry-7"></span></div>
            <button data-ak-ajax="f" data-ak-action="/x"></button>`
    })

    afterEach(() => {
        vi.useRealTimers()
        delete globalThis.Toast
        delete globalThis.initAllModules
    })

    it('says it on the label of the redrawn slot, and not in the toast', async () => {
        respond({
            message: 'Tarefa concluída.',
            messageLabel: 'entry-7',
            updatableSlots: [{id: 'slot', content: '<div id="slot"><span data-ak-message-label="entry-7" data-new></span></div>'}],
        })

        await send()

        const label = document.querySelector('[data-ak-message-label="entry-7"]')
        expect(label.hasAttribute('data-new')).toBe(true)
        expect(label.textContent).toBe('Tarefa concluída.')
        expect(Toast.open).not.toHaveBeenCalled()
    })

    it('falls back to the toast when the page has no such label', async () => {
        respond({message: 'Tarefa concluída.', messageLabel: 'entry-8'})

        await send()

        expect(Toast.open).toHaveBeenCalledWith({content: 'Tarefa concluída.', title: undefined, type: 'success'})
    })

    it('leaves an answer without a label to the toast', async () => {
        respond({message: 'Tarefa criada.'})

        await send()

        expect(Toast.open).toHaveBeenCalledOnce()
        expect(document.querySelector('[data-ak-message-label]').textContent).toBe('')
    })
})
