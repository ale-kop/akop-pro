import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

// The list answer a search gets back, by what was searched for.
let answers = {}

vi.mock('../../resources/js/modules/ajax', () => ({
    init: vi.fn(async (method, url) => {
        const term = new URL(url, 'http://x').searchParams.get('filter[search]') ?? ''
        return { json: async () => ({ updatableSlots: [{ id: 'customers-list-slot', content: answers[term] ?? list([]) }] }) }
    }),
    loadContent: vi.fn(async (url) => `<p data-preview-of="${url}">prévia</p>`),
    reportLoadFailure: vi.fn(),
}))

// The real one replaces the element by id; this does the same, minus the
// re-init of every module.
vi.mock('../../resources/js/modules/ajax-slot', () => ({
    updateSlots: vi.fn((data) => {
        data.updatableSlots.forEach(({ id, content }) => {
            document.getElementById(id).outerHTML = content
        })
    }),
}))

import * as ajax from '../../resources/js/modules/ajax'
import { init } from '../../resources/js/modules/customer-palette.js'

function row(id, name, { preview = true } = {}) {
    return `<a href="#c${id}" id="customer-option-${id}" role="option" aria-selected="false" data-palette-option
        data-ak-panel-open data-ak-panel-url="/customers/${id}/painel" data-ak-panel-size="wide"
        ${preview ? `data-preview-url="/customers/${id}/preview"` : ''}>${name}${preview ? '' : '<template data-palette-preview-inline><p data-own>Colega</p></template>'}</a>`
}

function list(rows) {
    return `<div id="customers-list-slot" role="listbox">${rows.join('')}</div>`
}

function palette(rows, { inDialog = false } = {}) {
    const body = `
        <div data-ak-customer-palette="/customers">
            <form data-palette-form>
                <input name="filter[search]" data-palette-input>
                <select name="filter[stage]" data-palette-stage><option value="">Todas</option><option value="3">Negociando</option></select>
                <div data-palette-scroll>${list(rows)}</div>
                <div data-palette-preview data-loading="false"></div>
            </form>
            <template data-palette-preview-empty><p data-empty>vazio</p></template>
            <template data-palette-preview-failed><p data-failed>falhou</p></template>
        </div>`

    document.body.innerHTML = inDialog ? `<dialog id="customer-palette" open><div data-content>${body}</div></dialog>` : body
    init()
}

const input = () => document.querySelector('[data-palette-input]')
const selected = () => document.querySelector('[aria-selected="true"]')?.id
const press = (key) => input().dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
const type = (value) => {
    input().value = value
    input().dispatchEvent(new Event('input', { bubbles: true }))
}

describe('the customer palette', () => {
    beforeEach(() => {
        vi.useFakeTimers()
        answers = {}
        ajax.init.mockClear()
        ajax.loadContent.mockClear()
        Element.prototype.scrollIntoView = vi.fn()
        window.Modal = { close: vi.fn(), loadFromURLAndOpen: vi.fn() }
    })

    afterEach(() => {
        vi.useRealTimers()
    })

    it('starts on the first row, and the field names it as its active descendant', () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])

        expect(selected()).toBe('customer-option-1')
        expect(input().getAttribute('aria-activedescendant')).toBe('customer-option-1')
    })

    it('moves the highlight with the arrows and stops at either end', () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])

        press('ArrowDown')
        press('ArrowDown')
        expect(selected()).toBe('customer-option-2')

        press('ArrowUp')
        press('ArrowUp')
        expect(selected()).toBe('customer-option-1')
    })

    it('opens the highlighted row with Enter, the way a click does', async () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])
        const clicked = vi.fn((e) => e.preventDefault())
        document.addEventListener('click', clicked, { once: true })

        press('ArrowDown')
        press('Enter')
        await vi.runAllTimersAsync()

        expect(clicked.mock.calls[0][0].target.id).toBe('customer-option-2')
    })

    it('searches once the typing settles, and highlights the first answer', async () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])
        answers.bru = list([row(2, 'Bruno')])

        type('b')
        type('bru')
        await vi.runAllTimersAsync()

        expect(ajax.init).toHaveBeenCalledOnce()
        expect(ajax.init.mock.calls[0][1]).toBe('/customers?filter%5Bsearch%5D=bru')
        expect(selected()).toBe('customer-option-2')
    })

    it('draws only the newest search when the answers arrive out of order', async () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])
        let late
        ajax.init.mockImplementationOnce(() => new Promise((resolve) => {
            late = () => resolve({ json: async () => ({ updatableSlots: [{ id: 'customers-list-slot', content: list([row(1, 'Ana')]) }] }) })
        }))
        answers.bru = list([row(2, 'Bruno')])

        type('a')
        await vi.advanceTimersByTimeAsync(250)
        type('bru')
        await vi.advanceTimersByTimeAsync(250)
        late()
        await vi.runAllTimersAsync()

        expect(document.getElementById('customer-option-1')).toBeNull()
        expect(selected()).toBe('customer-option-2')
    })

    /** The list on screen answers the previous search: opening its first row would open the wrong customer. */
    it('opens nobody when the search an Enter waited for failed', async () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])
        const clicked = vi.fn((e) => e.preventDefault())
        document.addEventListener('click', clicked)
        ajax.init.mockRejectedValueOnce(new Error('500'))
        const quiet = vi.spyOn(console, 'error').mockImplementation(() => {})

        type('bru')
        press('Enter')
        await vi.runAllTimersAsync()

        expect(clicked).not.toHaveBeenCalled()
        document.removeEventListener('click', clicked)
        quiet.mockRestore()
    })

    it('sends the stage with the search', async () => {
        palette([row(1, 'Ana')])

        const stage = document.querySelector('[data-palette-stage]')
        stage.value = '3'
        stage.dispatchEvent(new Event('change', { bubbles: true }))
        await vi.runAllTimersAsync()

        expect(new URL(ajax.init.mock.calls[0][1], 'http://x').searchParams.get('filter[stage]')).toBe('3')
    })

    /**
     * Enter opens what is on screen, so a name typed and entered inside the
     * debounce must not open whoever the previous list had first.
     */
    it('waits for the search when Enter comes before it', async () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])
        answers.bru = list([row(2, 'Bruno')])
        const clicked = vi.fn((e) => e.preventDefault())
        document.addEventListener('click', clicked, { once: true })

        type('bru')
        press('Enter')
        await vi.runAllTimersAsync()

        expect(clicked.mock.calls[0][0].target.id).toBe('customer-option-2')
    })

    it('lets the mouse highlight a row, but only when it actually moves', () => {
        palette([row(1, 'Ana'), row(2, 'Bruno'), row(3, 'Carla')])
        const over = (id, x, y) => document.getElementById(id).dispatchEvent(new MouseEvent('mousemove', { bubbles: true, clientX: x, clientY: y }))

        over('customer-option-3', 10, 10)
        expect(selected()).toBe('customer-option-3')

        // The arrows move on, and the list scrolls under a still mouse.
        press('ArrowUp')
        over('customer-option-1', 10, 10)
        expect(selected()).toBe('customer-option-2')
    })

    it('previews the highlighted customer once the highlight settles, and only fetches each once', async () => {
        palette([row(1, 'Ana'), row(2, 'Bruno')])
        await vi.runAllTimersAsync()

        const pane = document.querySelector('[data-palette-preview]')
        expect(pane.querySelector('[data-preview-of="/customers/1/preview"]')).not.toBeNull()

        press('ArrowDown')
        press('ArrowUp')
        await vi.runAllTimersAsync()

        // Ana from the cache; Bruno was crossed too fast to be asked for.
        expect(ajax.loadContent.mock.calls.map(([url]) => url)).toEqual(['/customers/1/preview'])
        expect(pane.querySelector('[data-preview-of="/customers/1/preview"]')).not.toBeNull()
    })

    it('draws a colleague thread its own pane without asking the server', async () => {
        palette([row(9, 'Pedro', { preview: false })])
        await vi.runAllTimersAsync()

        expect(ajax.loadContent).not.toHaveBeenCalled()
        expect(document.querySelector('[data-palette-preview] [data-own]')).not.toBeNull()
    })

    it('says so when a preview cannot be loaded', async () => {
        ajax.loadContent.mockRejectedValueOnce(new Error('500'))
        palette([row(1, 'Ana')])
        await vi.runAllTimersAsync()

        expect(document.querySelector('[data-palette-preview] [data-failed]')).not.toBeNull()
    })

    /** No keystroke will fix an ended session, so it is not left to look like an empty answer. */
    it('sends an ended session to the login, from the search and from the preview', async () => {
        const gone = Object.assign(new Error('401'), { response: { status: 401 } })
        ajax.reportLoadFailure.mockClear()
        ajax.loadContent.mockRejectedValueOnce(gone)
        palette([row(1, 'Ana')])
        await vi.runAllTimersAsync()

        ajax.init.mockRejectedValueOnce(gone)
        type('a')
        await vi.runAllTimersAsync()

        expect(ajax.reportLoadFailure).toHaveBeenCalledTimes(2)
    })

    it('says there is nothing to preview when the search found nobody', async () => {
        palette([row(1, 'Ana')])
        type('zzz')
        await vi.runAllTimersAsync()

        expect(document.querySelector('[data-palette-preview] [data-empty]')).not.toBeNull()
    })
})

describe('opening the palette', () => {
    beforeEach(() => {
        window.Modal = { close: vi.fn(), loadFromURLAndOpen: vi.fn() }
        window.SidePanel = { isOpen: vi.fn(() => false), close: vi.fn() }
    })

    const menu = '<a href="/customers" id="menu" data-ak-customer-palette-open="/customers/paleta">Clientes</a><dialog id="customer-palette"></dialog>'

    it('opens the dialog from the menu item, instead of going to the page', () => {
        document.body.innerHTML = menu

        const event = new MouseEvent('click', { bubbles: true, cancelable: true })
        document.getElementById('menu').dispatchEvent(event)

        expect(event.defaultPrevented).toBe(true)
        expect(window.Modal.loadFromURLAndOpen).toHaveBeenCalledWith('customer-palette', '/customers/paleta')
    })

    it('opens it with ⌘K and with Ctrl+K', () => {
        document.body.innerHTML = menu

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', metaKey: true, bubbles: true }))
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'K', ctrlKey: true, bubbles: true }))

        expect(window.Modal.loadFromURLAndOpen).toHaveBeenCalledTimes(2)
    })

    it('closes when the backdrop is clicked, and not when the palette is', () => {
        palette([row(1, 'Ana')], { inDialog: true })

        input().click()
        expect(window.Modal.close).not.toHaveBeenCalled()

        document.getElementById('customer-palette').click()
        expect(window.Modal.close).toHaveBeenCalledWith('customer-palette')
    })

    /** How /customers/{id} arrives: the list is covered until the panel closes, which redraws it. */
    it('previews nobody under a customer panel', async () => {
        vi.useFakeTimers()
        ajax.loadContent.mockClear()
        window.SidePanel.isOpen = () => true
        palette([row(1, 'Ana')])
        await vi.runAllTimersAsync()
        vi.useRealTimers()

        expect(ajax.loadContent).not.toHaveBeenCalled()
    })

    it('focuses the palette that is already the page, on /customers', () => {
        palette([row(1, 'Ana')])
        document.body.insertAdjacentHTML('beforeend', menu)

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', metaKey: true, bubbles: true }))

        expect(window.Modal.loadFromURLAndOpen).not.toHaveBeenCalled()
        expect(document.activeElement).toBe(input())
    })

    it('redraws the page palette, keeping its row and taking the typing back, when the panel over it closes', async () => {
        vi.useFakeTimers()
        window.matchMedia = () => ({ matches: true })
        ajax.init.mockClear()
        palette([row(1, 'Ana'), row(2, 'Bruno')])
        answers[''] = list([row(1, 'Ana'), row(2, 'Bruno renomeado')])
        press('ArrowDown')
        input().blur()

        document.dispatchEvent(new CustomEvent('ak:panel-closed'))
        await vi.runAllTimersAsync()
        vi.useRealTimers()
        delete window.matchMedia

        expect(ajax.init).toHaveBeenCalledOnce()
        expect(document.getElementById('customer-option-2').textContent).toBe('Bruno renomeado')
        expect(selected()).toBe('customer-option-2')
        expect(document.activeElement).toBe(input())
    })

    it('leaves the focus to a customer panel that is open over the page', () => {
        window.matchMedia = () => ({ matches: true })
        window.SidePanel.isOpen = () => true
        palette([row(1, 'Ana')])
        delete window.matchMedia

        expect(document.activeElement).not.toBe(input())
    })
})
