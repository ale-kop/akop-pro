import { beforeEach, describe, expect, it, vi } from 'vitest'
import { init } from '../../resources/js/modules/section-nav.js'

/*
 * "Nesta página" inside a customer's panel: the pill in the header and the
 * rail beside the content follow the panel's own scroll container — the pill
 * from outside it — scroll it rather than following the `#anchor`, and keep to
 * the links of their own panel.
 */
const links = (sections, prefix = '') => sections
    .map((s) => `<a href="#${s}" data-section-link="${s}" data-active="false" data-${prefix}link>${s}</a>`).join('')

function panel(id, sections) {
    return `
        <div data-panel-content>
            <header>
                <span data-current-section>Nesta página</span>
                <div popover>${links(sections, 'pill-')}</div>
            </header>
            <div data-panel-scroll id="${id}">
                <nav data-ak-section-nav>${links(sections, 'rail-')}</nav>
                ${sections.map((s) => `<div id="${s}"><h2 data-section-title>${s}</h2></div>`).join('')}
            </div>
        </div>`
}

describe('the section nav', () => {
    beforeEach(() => {
        vi.useRealTimers()
        history.replaceState(null, '', '/customers/1')
        document.body.innerHTML = panel('scroll', ['agenda', 'atividade'])
        HTMLElement.prototype.scrollTo = vi.fn()
        init()
    })

    // The pill's link — in the header, outside the scroll container.
    const link = (id) => document.querySelector(`[data-pill-link][data-section-link="${id}"]`)
    const rail = (id) => document.querySelector(`[data-rail-link][data-section-link="${id}"]`)

    it('starts on the first section', () => {
        expect(link('agenda').dataset.active).toBe('true')
    })

    it('scrolls the panel from the pill in its header, outside what scrolls', () => {
        const event = new MouseEvent('click', { bubbles: true, cancelable: true })
        link('atividade').dispatchEvent(event)

        expect(event.defaultPrevented).toBe(true)
        // On the panel's scroll container, not on the content around it.
        expect(HTMLElement.prototype.scrollTo.mock.contexts).toEqual([document.getElementById('scroll')])
        expect(location.hash).toBe('')
    })

    it('lights the picked section up at once, and names it on the dropdown', () => {
        link('atividade').click()

        expect(link('atividade').dataset.active).toBe('true')
        expect(rail('atividade').dataset.active).toBe('true')
        expect(link('agenda').dataset.active).toBe('false')
        expect(document.querySelector('[data-current-section]').textContent).toBe('atividade')
    })

    it('flashes the heading it arrived at', () => {
        vi.useFakeTimers()
        link('atividade').click()
        vi.advanceTimersByTime(600)

        expect(document.querySelector('#atividade [data-section-title]').classList.contains('animate-section-flash')).toBe(true)
    })

    /** The previous customer's panel must not answer for this one's. */
    it('keeps to the links of its own scroll container', () => {
        document.body.insertAdjacentHTML('beforeend', panel('other', ['negocios']))
        init()

        link('negocios').click()

        expect(link('negocios').dataset.active).toBe('true')
        expect(link('agenda').dataset.active).toBe('true')
    })

    /** The organization page has the same two navs, over the page's own scroll. */
    it('follows the page\'s scroll outside a panel', () => {
        document.body.innerHTML = `
            <div data-page-scroll id="page">
                <div popover>${links(['equipe', 'numeros'], 'pill-')}</div>
                <nav data-ak-section-nav>${links(['equipe', 'numeros'], 'rail-')}</nav>
                <div id="equipe"></div><div id="numeros"></div>
            </div>`
        init()

        link('numeros').click()

        expect(document.getElementById('page').scrollTo).toHaveBeenCalled()
        expect(rail('numeros').dataset.active).toBe('true')
    })

    it('finds a section that a slot update replaced', () => {
        document.getElementById('atividade').outerHTML = '<div id="atividade"><h2 data-section-title>nova</h2></div>'

        link('atividade').click()

        expect(document.getElementById('scroll').scrollTo).toHaveBeenCalled()
        expect(link('atividade').dataset.active).toBe('true')
    })
})
