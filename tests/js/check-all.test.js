import { beforeEach, describe, expect, it } from 'vitest'
import '../../resources/js/modules/check-all.js'

/*
 * "Marcar todas" on the pairing triage: one box that ticks or clears the
 * whole list, and follows the list back when it is ticked one by one.
 */
describe('a check-all box', () => {
    let master
    let boxes

    beforeEach(() => {
        document.body.innerHTML = `
            <form>
                <label data-ak-check-all="personal[]"><input type="checkbox"></label>
                <label><input type="checkbox" name="personal[]" value="1"></label>
                <label><input type="checkbox" name="personal[]" value="2"></label>
                <label><input type="checkbox" name="other[]" value="3"></label>
            </form>`
        master = document.querySelector('[data-ak-check-all] input')
        boxes = [...document.querySelectorAll('input[name="personal[]"]')]
    })

    const click = (input) => input.click()

    it('ticks and clears every box of its field, and only those', () => {
        click(master)
        expect(boxes.map((b) => b.checked)).toEqual([true, true])
        expect(document.querySelector('input[name="other[]"]').checked).toBe(false)

        click(master)
        expect(boxes.map((b) => b.checked)).toEqual([false, false])
    })

    it('is ticked only while every box is', () => {
        click(boxes[0])
        expect(master.checked).toBe(false)
        click(boxes[1])
        expect(master.checked).toBe(true)
        click(boxes[0])
        expect(master.checked).toBe(false)
    })

    it('never sends a value of its own', () => {
        expect(master.name).toBe('')
    })
})
