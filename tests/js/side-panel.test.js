import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../resources/js/modules/ajax', () => ({
    loadContent: vi.fn(async () => '<div data-panel-scroll tabindex="-1">conteúdo</div>'),
    reportLoadFailure: vi.fn(),
}))

import * as ajax from '../../resources/js/modules/ajax'
import SidePanel from '../../resources/js/modules/side-panel.js'

const panel = () => document.getElementById('side-panel')
const settle = () => new Promise((resolve) => setTimeout(resolve, 0))
const popped = () => new Promise((resolve) => window.addEventListener('popstate', resolve, { once: true }))
const click = (el, init = {}) => {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0, ...init })
    el.dispatchEvent(event)
    return event
}

function page(extra = '') {
    document.body.innerHTML = `
        <div id="behind" data-under-panel><input id="before"></div>
        <div id="side-panel-overlay" class="opacity-0 pointer-events-none"></div>
        <aside id="side-panel" class="translate-x-full"><div data-panel-placeholder></div></aside>
        <a id="ana" href="/customers/1" data-ak-panel-open data-ak-panel-url="/customers/1/painel" data-ak-panel-size="wide" data-ak-panel-href="/customers/1">Ana</a>
        <a id="bruno" href="/customers/2" data-ak-panel-open data-ak-panel-url="/customers/2/painel" data-ak-panel-size="wide" data-ak-panel-href="/customers/2">Bruno</a>
        <button id="plain" data-ak-panel-open data-ak-panel-url="/x">X</button>
        ${extra}`
}

describe('the side panel', () => {
    beforeEach(async () => {
        // Whatever the previous test left open is closed, through history if
        // it has to be, before the address is reset.
        if (SidePanel.isOpen() && history.state?.akPanel) {
            const back = popped()
            SidePanel.close()
            await back
        }
        history.replaceState(null, '', '/agenda')
        window.initAllModules = vi.fn()
        window.Modal = { close: vi.fn() }
        ajax.loadContent.mockClear()
        page()
    })

    it('opens at the size its opener asks for, and at the default otherwise', () => {
        click(document.getElementById('ana'))
        expect(panel().dataset.size).toBe('wide')

        click(document.getElementById('plain'))
        expect(panel().dataset.size).toBe('default')
    })

    it('keeps its width while it slides out', () => {
        click(document.getElementById('plain'))
        panel().dataset.size = 'wide'
        SidePanel.close()

        expect(panel().dataset.size).toBe('wide')
    })

    it('announces a close, and only of a panel that was open', () => {
        const closed = vi.fn()
        document.addEventListener('ak:panel-closed', closed)

        SidePanel.close()
        expect(closed).not.toHaveBeenCalled()

        click(document.getElementById('plain'))
        expect(SidePanel.isOpen()).toBe(true)
        SidePanel.close()

        expect(closed).toHaveBeenCalledOnce()
        expect(SidePanel.isOpen()).toBe(false)
        document.removeEventListener('ak:panel-closed', closed)
    })

    it('closes the dialog its opener sits in, or it would open behind it', () => {
        page('<dialog id="customer-palette" open><a id="row" href="/customers/3" data-ak-panel-open data-ak-panel-url="/customers/3/painel">Carla</a></dialog>')

        click(document.getElementById('row'))

        expect(window.Modal.close).toHaveBeenCalledWith('customer-palette')
        expect(SidePanel.isOpen()).toBe(true)
    })

    it('leaves a modified click on a link to the browser, for the tab it asks for', () => {
        const event = click(document.getElementById('ana'), { metaKey: true })

        expect(event.defaultPrevented).toBe(false)
        expect(SidePanel.isOpen()).toBe(false)
    })

    it('makes what the overlay covers inert, and gives it back on close', () => {
        click(document.getElementById('plain'))
        expect(document.getElementById('behind').hasAttribute('inert')).toBe(true)

        SidePanel.close()
        expect(document.getElementById('behind').hasAttribute('inert')).toBe(false)
    })

    it('leaves the page alone when it opens without an overlay', () => {
        document.getElementById('plain').dataset.akPanelOverlay = 'false'
        click(document.getElementById('plain'))

        expect(document.getElementById('behind').hasAttribute('inert')).toBe(false)
    })

    /**
     * The row was picked in the palette, whose dialog is still closing:
     * everything outside an open modal is inert, so the focus waits for it to
     * close — or the dialog would hand it back to what had it before.
     */
    it('waits for a closing dialog before it takes the focus', async () => {
        page('<dialog id="customer-palette" open></dialog>')
        click(document.getElementById('plain'))
        await settle()

        expect(document.activeElement.hasAttribute('data-panel-scroll')).toBe(false)

        const dialog = document.getElementById('customer-palette')
        dialog.removeAttribute('open')
        dialog.dispatchEvent(new Event('close'))

        expect(document.activeElement.hasAttribute('data-panel-scroll')).toBe(true)
    })

    it('moves the focus into what it loaded, and gives it back on close', async () => {
        document.getElementById('before').focus()

        click(document.getElementById('plain'))
        await settle()
        expect(document.activeElement.hasAttribute('data-panel-scroll')).toBe(true)

        SidePanel.close()
        expect(document.activeElement.id).toBe('before')
    })

    describe('with an address', () => {
        it('puts the address in the bar, and Back closes the panel', async () => {
            click(document.getElementById('ana'))
            expect(location.pathname).toBe('/customers/1')

            const back = popped()
            history.back()
            await back

            expect(SidePanel.isOpen()).toBe(false)
            expect(location.pathname).toBe('/agenda')
        })

        it('closes by going back, so the × leaves the bar on the page underneath', async () => {
            click(document.getElementById('ana'))

            const back = popped()
            SidePanel.close()
            await back

            expect(SidePanel.isOpen()).toBe(false)
            expect(location.pathname).toBe('/agenda')
        })

        it('keeps one entry however many customers it shows in a row', async () => {
            click(document.getElementById('ana'))
            click(document.getElementById('bruno'))
            expect(location.pathname).toBe('/customers/2')

            // One Back leaves the panel; it does not walk back through Ana.
            const back = popped()
            history.back()
            await back

            expect(SidePanel.isOpen()).toBe(false)
            expect(location.pathname).toBe('/agenda')
        })

        it('reopens on Forward', async () => {
            click(document.getElementById('ana'))
            const back = popped()
            history.back()
            await back
            ajax.loadContent.mockClear()

            const forward = popped()
            history.forward()
            await forward

            expect(SidePanel.isOpen()).toBe(true)
            expect(panel().dataset.size).toBe('wide')
            expect(ajax.loadContent).toHaveBeenCalledWith('/customers/1/painel')
        })

        /**
         * A jump to an `#anchor` adds an entry at the same address, with no
         * state, and fires popstate as Back would.
         */
        it('stays open through a jump to an anchor inside it', () => {
            click(document.getElementById('ana'))

            history.pushState(null, '', '/customers/1#interaction-9')
            window.dispatchEvent(new PopStateEvent('popstate', { state: null }))

            expect(SidePanel.isOpen()).toBe(true)
        })

        /** What `/customers/{id}` is: the panel drawn open, its address the page's own. */
        it('sends the bar to `data-closes-to` when a panel the page arrived with closes', () => {
            history.replaceState(null, '', '/customers/1')
            panel().classList.remove('translate-x-full')
            panel().dataset.closesTo = '/customers'

            SidePanel.close()

            expect(location.pathname).toBe('/customers')
            expect(panel().dataset.closesTo).toBeUndefined()
        })
    })

    describe('Esc', () => {
        const esc = (target = document.body) => {
            const event = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })
            target.dispatchEvent(event)
            return event
        }

        it('closes the panel', () => {
            click(document.getElementById('plain'))
            esc()

            expect(SidePanel.isOpen()).toBe(false)
        })

        it('is the field\'s, inside a field', () => {
            click(document.getElementById('plain'))
            esc(document.getElementById('before'))

            expect(SidePanel.isOpen()).toBe(true)
        })

        it('is the dialog\'s, with a dialog over the panel', () => {
            page('<dialog id="main-modal" open></dialog>')
            click(document.getElementById('plain'))
            esc()

            expect(SidePanel.isOpen()).toBe(true)
        })
    })
})
