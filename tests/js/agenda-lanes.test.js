import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { STORAGE_KEY, init } from '../../resources/js/modules/agenda-lanes.js'

/*
 * An agenda column's colour: picked from its ⋮ menu, kept by the browser like
 * the page's background, put back whenever the board is drawn again.
 */
const lane = (column, fallback) => `
    <div data-ak-lane="${column}" data-lane="${fallback}" data-lane-default="${fallback}">
        <button data-ak-lane-color="slate" data-selected="${fallback === 'slate'}"></button>
        <button data-ak-lane-color="violet" data-selected="${fallback === 'violet'}"></button>
        <button data-ak-lane-color="amber" data-selected="false"></button>
        <button data-ak-lane-reset></button>
    </div>`

const column = (key) => document.querySelector(`[data-ak-lane="${key}"]`)
const pick = (key, color) => column(key).querySelector(`[data-ak-lane-color="${color}"]`).click()
const saved = () => JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}')

describe('an agenda column colour', () => {
    beforeEach(() => {
        localStorage.clear()
        document.body.innerHTML = lane('mon', 'slate') + lane('sat', 'violet')
    })

    afterEach(() => {
        vi.restoreAllMocks()
    })

    it('takes the colour picked, ticks it, and keeps it for that column only', () => {
        pick('mon', 'amber')

        expect(column('mon').dataset.lane).toBe('amber')
        expect(column('mon').querySelector('[data-ak-lane-color="amber"]').dataset.selected).toBe('true')
        expect(column('mon').querySelector('[data-ak-lane-color="slate"]').dataset.selected).toBe('false')
        expect(column('sat').dataset.lane).toBe('violet')
        expect(saved()).toEqual({mon: 'amber'})
    })

    it('comes back in the stored colour when the board is drawn again', () => {
        pick('sat', 'amber')

        // The week navigated to: the server's defaults, then init().
        document.body.innerHTML = lane('mon', 'slate') + lane('sat', 'violet')
        init()

        expect(column('sat').dataset.lane).toBe('amber')
        expect(column('sat').querySelector('[data-ak-lane-color="amber"]').dataset.selected).toBe('true')
        expect(column('mon').dataset.lane).toBe('slate')
    })

    it('goes back to its default and forgets the choice', () => {
        pick('mon', 'amber')
        column('mon').querySelector('[data-ak-lane-reset]').click()

        expect(column('mon').dataset.lane).toBe('slate')
        expect(column('mon').querySelector('[data-ak-lane-color="slate"]').dataset.selected).toBe('true')
        expect(saved()).toEqual({})
    })

    it('ignores a stored colour the column does not offer, and storage that is not an object', () => {
        localStorage.setItem(STORAGE_KEY, JSON.stringify({mon: 'chartreuse'}))
        init()
        expect(column('mon').dataset.lane).toBe('slate')

        localStorage.setItem(STORAGE_KEY, '[1,2]')
        init()
        expect(column('mon').dataset.lane).toBe('slate')
        // …and a pick over it is kept, not lost inside an array.
        pick('mon', 'amber')
        expect(saved()).toEqual({mon: 'amber'})

        localStorage.setItem(STORAGE_KEY, '{nope')
        init()
        expect(column('mon').dataset.lane).toBe('slate')
    })

    it('still repaints the page when the browser refuses to store', () => {
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('blocked')
        })

        pick('mon', 'amber')

        expect(column('mon').dataset.lane).toBe('amber')
    })
})
