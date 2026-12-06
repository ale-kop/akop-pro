import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../resources/js/modules/ajax', () => ({
    init: vi.fn(async () => ({ json: async () => ({ updatableSlots: [] }) })),
}))
vi.mock('../../resources/js/modules/ajax-slot', () => ({ updateSlots: vi.fn() }))
vi.mock('../../resources/js/modules/ajax-post', () => ({ showWarning: vi.fn() }))

import * as ajax from '../../resources/js/modules/ajax'
import { init } from '../../resources/js/modules/execute-filters.js'

/*
 * A customer's timeline: "Ver mais" writes how far the list is open into the
 * form, and a new search must start again from the first page instead of
 * carrying that number into a different question.
 */
describe('a filter trigger', () => {
    const config = (extra) => JSON.stringify({ formId: 'f', url: '/clientes/1', ...extra }).replaceAll('"', '&quot;')

    beforeEach(() => {
        ajax.init.mockClear()
        document.body.innerHTML = `
            <form id="f">
                <input type="hidden" name="filter[shown]" value="">
                <input name="filter[search]" data-ak-filters="${config({ event: 'keypress', reset: ['filter[shown]'] })}">
                <button type="button" id="more" data-ak-filters="${config({ setFilters: { 'filter[shown]': 40 } })}"></button>
            </form>`
        init()
    })

    const requested = () => new URL(ajax.init.mock.calls.at(-1)[1], 'http://x').searchParams

    it('carries what "Ver mais" opened', () => {
        document.getElementById('more').click()

        expect(requested().get('filter[shown]')).toBe('40')
    })

    it('clears the fields it resets before a new search', () => {
        document.getElementById('more').click()

        const search = document.querySelector('[name="filter[search]"]')
        search.value = 'orçamento'
        search.dispatchEvent(new KeyboardEvent('keypress', { key: 'Enter', bubbles: true }))

        expect(requested().get('filter[shown]')).toBe('')
        expect(requested().get('filter[search]')).toBe('orçamento')
        expect(document.querySelector('[name="filter[shown]"]').value).toBe('')
    })

    /**
     * A customer's timeline searched inside the side panel: the address bar
     * is the page's under it, and must not take the timeline's terms.
     */
    it('leaves the address bar alone inside the side panel', () => {
        history.replaceState(null, '', '/calendar')
        const form = document.getElementById('f')
        document.body.innerHTML = '<aside id="side-panel"></aside>'
        document.getElementById('side-panel').appendChild(form)
        init()

        const search = document.querySelector('[name="filter[search]"]')
        search.value = 'orçamento'
        search.dispatchEvent(new KeyboardEvent('keypress', { key: 'Enter', bubbles: true }))

        expect(requested().get('filter[search]')).toBe('orçamento')
        expect(location.search).toBe('')
    })

    it('writes the filter into the address bar on the page', () => {
        history.replaceState(null, '', '/calendar')

        const search = document.querySelector('[name="filter[search]"]')
        search.value = 'orçamento'
        search.dispatchEvent(new KeyboardEvent('keypress', { key: 'Enter', bubbles: true }))

        expect(new URLSearchParams(location.search).get('filter[search]')).toBe('orçamento')
    })

    it('waits for Enter', () => {
        const search = document.querySelector('[name="filter[search]"]')
        search.dispatchEvent(new KeyboardEvent('keypress', { key: 'a', bubbles: true }))

        expect(ajax.init).not.toHaveBeenCalled()
    })
})
