import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { init } from '../../resources/js/modules/agenda-entry.js'

/*
 * Finishing a task answers the tap at once, and the row the server sends back
 * plays the check landing — once.
 */
describe('an agenda entry', () => {
    const card = (done = false) => `
        <div data-entry-id="7" data-done="${done}">
            <label data-ak-entry-toggle="7"></label>
            <span>Ligar</span>
        </div>`

    beforeEach(() => {
        document.body.innerHTML = `<div id="list">${card()}</div><div id="modal">${card()}</div>`
    })

    it('flips every copy of the entry on the page the moment the box is pressed', () => {
        document.querySelector('#list [data-ak-entry-toggle]').click()

        document.querySelectorAll('[data-entry-id="7"]').forEach((entry) => {
            expect(entry.dataset.done).toBe('true')
        })
    })

    it('marks the row that comes back, and only the first time', () => {
        document.querySelector('#list [data-ak-entry-toggle]').click()

        // The slot comes back: new elements, already done.
        document.getElementById('list').innerHTML = card(true)
        init()
        expect(document.querySelector('#list [data-entry-id="7"]').dataset.just).toBe('done')

        document.getElementById('list').innerHTML = card(true)
        init()
        expect(document.querySelector('#list [data-entry-id="7"]').dataset.just).toBeUndefined()
    })

    it('says undone when a finished task is reopened', () => {
        document.body.innerHTML = card(true)
        document.querySelector('[data-ak-entry-toggle]').click()

        document.body.innerHTML = card(false)
        init()

        expect(document.querySelector('[data-entry-id="7"]').dataset.just).toBe('undone')
    })

    // A field edited in place (x-forms.inline-edit): the root carries the
    // id, its hidden submit is what saves.
    const field = `
        <div data-ak-inline-edit data-ak-entry-edited="7">
            <span data-ak-inline-edit-display>Ligar</span>
            <button class="hidden" data-ak-ajax="f" data-ak-inline-edit-submit></button>
        </div>`

    it('marks an entry edited in place when the field saves', () => {
        document.body.innerHTML = `${card()}${field}`
        document.querySelector('[data-ak-inline-edit-submit]').click()

        document.body.innerHTML = card()
        init()

        expect(document.querySelector('[data-entry-id="7"]').dataset.just).toBe('edited')
    })

    it('does not mark it for the click that only opens the field', () => {
        document.body.innerHTML = `${card()}${field}`
        document.querySelector('[data-ak-inline-edit-display]').click()

        document.body.innerHTML = card()
        init()

        expect(document.querySelector('[data-entry-id="7"]').dataset.just).toBeUndefined()
    })
})

/*
 * The box and "Concluir" carry `data-ak-ajax`, and ajax-post.js stops every
 * such click at <body>. A listener on `document` in the bubbling phase never
 * heard one: in the app, nothing above ran at all.
 */
describe('an agenda entry, with ajax-post on the page', () => {
    const stopAtBody = (e) => {
        if (e.target.closest('[data-ak-ajax]')) e.stopPropagation()
    }

    beforeEach(() => {
        document.body.addEventListener('click', stopAtBody)
        document.body.innerHTML = `
            <div data-entry-id="7" data-done="false">
                <label data-ak-ajax="f" data-ak-entry-toggle="7"></label>
            </div>`
    })

    afterEach(() => {
        document.body.removeEventListener('click', stopAtBody)
        vi.useRealTimers()
    })

    it('still hears the box', () => {
        document.querySelector('[data-ak-entry-toggle]').click()

        expect(document.querySelector('[data-entry-id="7"]').dataset.done).toBe('true')
    })

    it('throws confetti when a task is finished', () => {
        vi.useFakeTimers()
        document.querySelector('[data-ak-entry-toggle]').click()

        expect(document.querySelectorAll('[data-ak-celebration]')).toHaveLength(1)

        // Gone on its own, leaving nothing on the page.
        vi.advanceTimersByTime(1200)
        expect(document.querySelector('[data-ak-celebration]')).toBeNull()
    })

    it('throws none when one is reopened', () => {
        document.querySelector('[data-entry-id="7"]').dataset.done = 'true'
        document.querySelector('[data-ak-entry-toggle]').click()

        expect(document.querySelector('[data-ak-celebration]')).toBeNull()
    })
})
