import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { FADE_MS, SHOWN_MS, showLabel } from '../../resources/js/modules/message-label.js'

/*
 * The server's answer said on the entry it is about, in the toast's tone, and
 * gone on its own — or `false`, so the caller still has the toast, when the
 * page has nowhere to say it.
 */
describe('a message label', () => {
    const labels = () => document.querySelectorAll('[data-ak-message-label="entry-7"]')

    beforeEach(() => {
        vi.useFakeTimers()
        document.body.innerHTML = `
            <div id="toast-template"
                data-tone-success="bg-good-soft border-good-line text-good-ink"
                data-tone-warning="bg-hot-soft border-hot-line text-hot-ink"></div>
            <div id="board"><span data-ak-message-label="entry-7"></span></div>
            <div id="modal"><span data-ak-message-label="entry-7"></span></div>
            <span data-ak-message-label="entry-8"></span>`
    })

    afterEach(() => {
        vi.useRealTimers()
    })

    it('says the message on every copy of the entry, in the toast tone', () => {
        expect(showLabel({messageLabel: 'entry-7', message: 'Tarefa concluída.'})).toBe(true)

        labels().forEach((label) => {
            expect(label.textContent).toBe('Tarefa concluída.')
            expect(label.dataset.shown).toBe('true')
            expect([...label.classList]).toEqual(['bg-good-soft', 'border-good-line', 'text-good-ink'])
        })
        expect(document.querySelector('[data-ak-message-label="entry-8"]').dataset.shown).toBeUndefined()
    })

    it('fades and then empties itself', () => {
        showLabel({messageLabel: 'entry-7', message: 'Tarefa concluída.'})

        vi.advanceTimersByTime(SHOWN_MS)
        expect(labels()[0].dataset.leaving).toBe('true')
        expect(labels()[0].dataset.shown).toBe('true')

        vi.advanceTimersByTime(FADE_MS)
        expect(labels()[0].dataset.shown).toBeUndefined()
        expect(labels()[0].dataset.leaving).toBeUndefined()
        expect(labels()[0].textContent).toBe('')
    })

    it('restarts the clock, and swaps the tone, for a second answer', () => {
        showLabel({messageLabel: 'entry-7', message: 'Tarefa concluída.'})
        vi.advanceTimersByTime(SHOWN_MS - 100)

        showLabel({messageLabel: 'entry-7', message: 'Cuidado.', type: 'warning'})
        vi.advanceTimersByTime(SHOWN_MS - 100)

        expect(labels()[0].dataset.leaving).toBeUndefined()
        expect(labels()[0].textContent).toBe('Cuidado.')
        expect([...labels()[0].classList]).toEqual(['bg-hot-soft', 'border-hot-line', 'text-hot-ink'])
    })

    it('answers false when the page has no such label, so the toast still says it', () => {
        expect(showLabel({messageLabel: 'entry-99', message: 'Tarefa concluída.'})).toBe(false)
        expect(showLabel({messageLabel: 'entry"] , *', message: 'x'})).toBe(false)
    })
})
