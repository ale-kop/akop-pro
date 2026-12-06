import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { init, looks } from '../../resources/js/modules/follow-up-queue.js'

/*
 * "Para decidir hoje": one card on top, the rest as a pile under it. The module
 * picks which card shows and how each page of the pile is drawn, and never
 * builds markup — so these tests read the data attributes the Blade styles.
 */

function mount(total = 4) {
    const cards = Array.from({length: total}, (_, i) => `
        <article data-queue-card data-index="${i}" data-state="${i === 0 ? 'current' : 'hidden'}">card ${i}</article>`).join('')

    const rows = Array.from({length: total}, (_, i) => `
        <a href="#c${i}" data-queue-pick="${i}" data-look="tucked" data-first="false">row ${i}</a>`).join('')

    document.body.innerHTML = `
        <div data-ak-follow-up-queue>
            <span data-queue-position>1</span>
            <button type="button" data-queue-step="-1">‹</button>
            <button type="button" data-queue-step="1">›</button>
            ${cards}
            <div data-queue-pile data-open="false">${rows}<button type="button" data-queue-pile-close>Fechar lista</button></div>
            <form id="f" class="contents"></form>
            <a href="https://wa.me/5520999990000" target="_blank" data-ak-follow-up-send="send">Abrir</a>
            <button id="send" hidden>send</button>
        </div>`

    init()

    return document.querySelector('[data-ak-follow-up-queue]')
}

const states = () => [...document.querySelectorAll('[data-queue-card]')].map((c) => c.dataset.state)
const pileOrder = () => [...document.querySelectorAll('[data-queue-pick]')].map((r) => `${r.dataset.queuePick}:${r.dataset.look}`)
const row = (i) => document.querySelector(`[data-queue-pick="${i}"]`)
const pile = () => document.querySelector('[data-queue-pile]')

function hoverCapable(touch) {
    window.matchMedia = (query) => ({
        matches: query === '(hover: none)' ? touch : query === '(prefers-reduced-motion: reduce)',
    })
}

describe('the pile under the card', () => {
    beforeEach(() => hoverCapable(false))
    afterEach(() => vi.useRealTimers())

    it('names the next card, shows two more as edges and tucks the rest away', () => {
        expect(looks(5, 0, false).map((r) => `${r.index}:${r.look}`))
            .toEqual(['1:front', '2:edge1', '3:edge2', '4:tucked', '0:self'])
    })

    it('wraps round, so the card after the last is the first', () => {
        expect(looks(3, 2, false).map((r) => r.index)).toEqual([0, 1, 2])
    })

    it('is drawn from the current card as soon as the module starts', () => {
        mount(4)

        expect(pileOrder()).toEqual(['1:front', '2:edge1', '3:edge2', '0:self'])
        expect(row(1).dataset.first).toBe('true')
    })

    it('puts the picked card on top and redraws the pile after it', () => {
        mount(4)

        row(2).click()

        expect(states()).toEqual(['hidden', 'hidden', 'current', 'hidden'])
        expect(pileOrder()).toEqual(['3:front', '0:edge1', '1:edge2', '2:self'])
        expect(document.querySelector('[data-queue-position]').textContent).toBe('3')
    })

    it('steps with the arrows and stops at either end', () => {
        mount(3)
        const [prev, next] = document.querySelectorAll('[data-queue-step]')

        expect(prev.disabled).toBe(true)

        next.click()
        next.click()

        expect(states()).toEqual(['hidden', 'hidden', 'current'])
        expect(next.disabled).toBe(true)
        expect(prev.disabled).toBe(false)
    })

    it('lays itself out as a list while a mouse is over it', () => {
        mount(4)

        row(1).dispatchEvent(new PointerEvent('pointerover', {bubbles: true, pointerType: 'mouse'}))
        expect(pile().dataset.open).toBe('hover')
        expect(pileOrder()).toEqual(['1:open', '2:open', '3:open', '0:self'])

        row(1).dispatchEvent(new PointerEvent('pointerout', {bubbles: true, pointerType: 'mouse', relatedTarget: document.body}))
        expect(pile().dataset.open).toBe('false')
        expect(pileOrder()[0]).toBe('1:front')
    })

    it('ignores a touch pretending to hover', () => {
        mount(4)

        row(1).dispatchEvent(new PointerEvent('pointerover', {bubbles: true, pointerType: 'touch'}))

        expect(pile().dataset.open).toBe('false')
    })

    it('on a phone, opens on the first tap and picks on the second', () => {
        hoverCapable(true)
        mount(4)

        row(3).click()
        expect(pile().dataset.open).toBe('tap')
        expect(states()[0]).toBe('current')

        row(3).click()
        expect(states()).toEqual(['hidden', 'hidden', 'hidden', 'current'])
        expect(pile().dataset.open).toBe('false')
    })

    it('folds back with "Fechar lista"', () => {
        hoverCapable(true)
        mount(4)

        row(1).click()
        document.querySelector('[data-queue-pile-close]').click()

        expect(pile().dataset.open).toBe('false')
        expect(states()[0]).toBe('current')
    })

    it('lets the card leave before the next one arrives', () => {
        window.matchMedia = () => ({matches: false})
        vi.useFakeTimers()
        mount(3)

        row(1).click()
        expect(states()[0]).toBe('leaving')

        vi.advanceTimersByTime(200)
        expect(states()[1]).toBe('entering')
    })
})

describe('the WhatsApp answer', () => {
    it('records the answer and still lets the link open', () => {
        hoverCapable(false)
        mount(2)

        const recorded = vi.fn()
        document.getElementById('send').addEventListener('click', recorded)

        const link = document.querySelector('[data-ak-follow-up-send]')
        const event = new MouseEvent('click', {bubbles: true, cancelable: true})
        link.dispatchEvent(event)

        expect(recorded).toHaveBeenCalledOnce()
        expect(event.defaultPrevented).toBe(false)
    })

    it('records a middle click, which opens a tab without a click event', () => {
        hoverCapable(false)
        mount(2)

        const recorded = vi.fn()
        document.getElementById('send').addEventListener('click', recorded)

        const link = document.querySelector('[data-ak-follow-up-send]')
        link.dispatchEvent(new MouseEvent('auxclick', {bubbles: true, cancelable: true, button: 1}))

        expect(recorded).toHaveBeenCalledOnce()
    })

    it('records nothing for a right click, which opens nothing', () => {
        hoverCapable(false)
        mount(2)

        const recorded = vi.fn()
        document.getElementById('send').addEventListener('click', recorded)

        const link = document.querySelector('[data-ak-follow-up-send]')
        link.dispatchEvent(new MouseEvent('auxclick', {bubbles: true, cancelable: true, button: 2}))

        expect(recorded).not.toHaveBeenCalled()
    })
})
