import { beforeEach, describe, expect, it, vi } from 'vitest'
import { FOLD_AFTER, init } from '../../resources/js/modules/customer-identity.js'

/*
 * The name of a customer's panel moving into its header once the row with the
 * name has scrolled away, and the details it drops down folding back as the
 * reading moves on.
 *
 * jsdom lays nothing out, so where the name row is gets stubbed: `anchorBottom`
 * is its bottom edge, against a scroll container whose top is at 60px.
 */
let anchorBottom

function panel() {
    document.body.innerHTML = `
        <div data-panel-content>
            <div data-ak-identity data-stuck="false" data-open="false">
                <div id="customer-identity-bar-slot">
                    <button type="button" data-identity-toggle aria-expanded="false">Marina</button>
                </div>
            </div>
            <div data-panel-scroll id="scroll">
                <div data-identity-anchor>Marina</div>
            </div>
        </div>`

    document.getElementById('scroll').getBoundingClientRect = () => ({ top: 60, bottom: 760 })
    document.querySelector('[data-identity-anchor]').getBoundingClientRect = () => ({ top: anchorBottom - 56, bottom: anchorBottom })
}

const header = () => document.querySelector('[data-ak-identity]')
const toggle = () => document.querySelector('[data-identity-toggle]')
const scroller = () => document.getElementById('scroll')

// Moves the panel to `y`, with the name row this far above or below its top.
function scrollTo(y, bottom) {
    scroller().scrollTop = y
    anchorBottom = bottom
    scroller().dispatchEvent(new Event('scroll'))
}

describe('the customer identity in the panel header', () => {
    beforeEach(() => {
        vi.spyOn(window, 'requestAnimationFrame').mockImplementation((cb) => { cb(); return 0 })
        anchorBottom = 140
        panel()
        init()
    })

    it('says "Cliente" while the name is on screen', () => {
        expect(header().dataset.stuck).toBe('false')
    })

    it('takes the name up once its row has scrolled out of the panel', () => {
        scrollTo(100, 40)
        expect(header().dataset.stuck).toBe('true')

        scrollTo(10, 130)
        expect(header().dataset.stuck).toBe('false')
    })

    it('already knows, when the panel opens scrolled down', () => {
        anchorBottom = 20
        panel()
        init()

        expect(header().dataset.stuck).toBe('true')
    })

    it('drops the details down from the name, and back', () => {
        scrollTo(300, -100)

        toggle().click()
        expect(header().dataset.open).toBe('true')
        expect(toggle().getAttribute('aria-expanded')).toBe('true')

        toggle().click()
        expect(header().dataset.open).toBe('false')
        expect(toggle().getAttribute('aria-expanded')).toBe('false')
    })

    it('folds them back once the reading moves on past where they opened', () => {
        scrollTo(300, -100)
        toggle().click()

        scrollTo(300 + FOLD_AFTER, -148)
        expect(header().dataset.open).toBe('true')

        scrollTo(300 + FOLD_AFTER + 1, -149)
        expect(header().dataset.open).toBe('false')
        expect(toggle().getAttribute('aria-expanded')).toBe('false')
    })

    it('keeps them open going back up, and folds from where the reading went', () => {
        scrollTo(300, -100)
        toggle().click()

        scrollTo(200, 0)
        expect(header().dataset.open).toBe('true')

        // Folding is now counted from 200, not from where they opened.
        scrollTo(200 + FOLD_AFTER + 1, -49)
        expect(header().dataset.open).toBe('false')
    })

    it('folds them back when the name is on screen again', () => {
        scrollTo(300, -100)
        toggle().click()

        scrollTo(0, 140)
        expect(header().dataset.stuck).toBe('false')
        expect(header().dataset.open).toBe('false')
    })

    it('keeps them open over a redraw of the slot, and tells the new toggle', () => {
        scrollTo(300, -100)
        toggle().click()

        document.getElementById('customer-identity-bar-slot').outerHTML = `
            <div id="customer-identity-bar-slot">
                <button type="button" data-identity-toggle aria-expanded="false">Marina O.</button>
            </div>`
        init()

        expect(header().dataset.open).toBe('true')
        expect(toggle().getAttribute('aria-expanded')).toBe('true')
    })
})
