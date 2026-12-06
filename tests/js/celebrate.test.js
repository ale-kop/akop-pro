import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { PIECES, celebrate, celebrateAt } from '../../resources/js/modules/celebrate.js'

/*
 * The confetti for a finished task: from the point that was pressed, a
 * handful of bits, gone on their own — and nothing at all for whoever asked
 * the system for less motion.
 */
describe('celebrate', () => {
    beforeEach(() => {
        vi.useFakeTimers()
        document.body.innerHTML = ''
        delete window.matchMedia
    })

    afterEach(() => {
        vi.useRealTimers()
        delete window.matchMedia
    })

    it('bursts from the point it is given, in the top layer, and clears itself', () => {
        const host = celebrate(120, 340)

        expect(host.getAttribute('popover')).toBe('manual')
        expect(host.style.left).toBe('120px')
        expect(host.style.top).toBe('340px')
        expect(host.style.pointerEvents).toBe('none')
        expect(host.children).toHaveLength(PIECES)

        vi.advanceTimersByTime(1100)
        expect(document.querySelector('[data-ak-celebration]')).toBeNull()
    })

    it('aims at the control when the press came from the keyboard', () => {
        const button = document.createElement('button')
        button.getBoundingClientRect = () => ({left: 100, top: 200, width: 80, height: 40})
        document.body.appendChild(button)

        // `detail` 0 is the keyboard's mark; the position is not to be
        // trusted then, whatever it says.
        const host = celebrateAt(new MouseEvent('click', {detail: 0, clientX: 5, clientY: 5}), button)

        expect(host.style.left).toBe('140px')
        expect(host.style.top).toBe('220px')
    })

    it('aims at the pointer when there is one', () => {
        const button = document.createElement('button')
        const host = celebrateAt(new MouseEvent('click', {detail: 1, clientX: 33, clientY: 44}), button)

        expect(host.style.left).toBe('33px')
        expect(host.style.top).toBe('44px')
    })

    it('does nothing for reduced motion', () => {
        window.matchMedia = (query) => ({matches: query === '(prefers-reduced-motion: reduce)'})

        expect(celebrate(10, 10)).toBeNull()
        expect(document.querySelector('[data-ak-celebration]')).toBeNull()
    })
})
