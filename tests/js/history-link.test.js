import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../resources/js/modules/ajax', () => ({
    init: vi.fn(async () => ({ json: async () => ({ updatableSlots: [{ id: 'customer-timeline-slot', content: '' }] }) })),
}))
vi.mock('../../resources/js/modules/ajax-slot', () => ({
    // Stands in for the timeline coming back with the message drawn.
    updateSlots: vi.fn(() => {
        document.getElementById('customer-timeline-slot').innerHTML = '<div id="interaction-99" data-focus="false"></div>'
    }),
}))

import * as ajax from '../../resources/js/modules/ajax'
import '../../resources/js/modules/history-link.js'

/*
 * "Ver no histórico": a message already on the page is scrolled to and marked
 * without leaving; one that is not is left to the link's own address, which
 * asks the server for the window around it.
 */
describe('a history link', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <a id="here" href="/customers/1?filter%5Baround%5D=7#interaction-7" data-ak-history-link="interaction-7">ver</a>
            <a id="away" href="/customers/1?filter%5Baround%5D=99#interaction-99" data-ak-history-link="interaction-99">ver</a>
            <div id="interaction-7" data-focus="false"></div>
            <div id="interaction-8" data-focus="true"></div>`
        Element.prototype.scrollIntoView = vi.fn()
    })

    const click = (el, init = {}) => {
        const event = new MouseEvent('click', {bubbles: true, cancelable: true, button: 0, ...init})
        el.dispatchEvent(event)
        return event
    }

    it('scrolls to a message that is on the page, marks it and does not navigate', () => {
        const event = click(document.getElementById('here'))

        expect(event.defaultPrevented).toBe(true)
        expect(document.getElementById('interaction-7').dataset.focus).toBe('true')
        expect(document.getElementById('interaction-8').dataset.focus).toBe('false')
        expect(Element.prototype.scrollIntoView).toHaveBeenCalledOnce()
    })

    it('leaves the click alone when the message is not on the page', () => {
        const event = click(document.getElementById('away'))

        expect(event.defaultPrevented).toBe(false)
        expect(Element.prototype.scrollIntoView).not.toHaveBeenCalled()
    })

    /**
     * In the customer's panel the address is asked for as JSON — the timeline
     * around the message — so the panel keeps what it was opened over.
     */
    it('redraws the timeline around a message that is not drawn, inside the panel', async () => {
        document.body.innerHTML = `
            <aside id="side-panel">
                <a id="away" href="/customers/1?filter%5Baround%5D=99#interaction-99" data-ak-history-link="interaction-99">ver</a>
                <div id="customer-timeline-slot"></div>
            </aside>`

        const event = click(document.getElementById('away'))
        await new Promise((resolve) => setTimeout(resolve, 0))

        expect(event.defaultPrevented).toBe(true)
        expect(ajax.init).toHaveBeenCalledWith('GET', expect.stringMatching(/\/customers\/1\?filter%5Baround%5D=99$/))
        expect(document.getElementById('interaction-99').dataset.focus).toBe('true')
    })

    it('leaves a click that opens a new tab alone', () => {
        const event = click(document.getElementById('here'), {ctrlKey: true})

        expect(event.defaultPrevented).toBe(false)
        expect(document.getElementById('interaction-8').dataset.focus).toBe('true')
    })
})
