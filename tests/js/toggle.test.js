import { beforeEach, describe, expect, it } from 'vitest'
import '../../resources/js/modules/toggle.js'

/*
 * The agenda's pencil swaps a row for its edit form: one trigger, two ids.
 * A flex element flips `hidden flex` together, or it comes back as a block.
 */
describe('a toggle', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="view" class="flex"></div>
            <form id="edit" class="hidden flex-col"></form>
            <button data-ak-toggle="view edit" data-ak-toggle-classes="hidden flex"></button>
            <button id="one" data-ak-toggle="edit" data-ak-toggle-classes="hidden"></button>`
    })

    it('swaps every element it names, and back', () => {
        const swap = document.querySelector('[data-ak-toggle="view edit"]')

        const classes = (id) => [...document.getElementById(id).classList].sort()

        swap.click()
        expect(classes('view')).toEqual(['hidden'])
        expect(classes('edit')).toEqual(['flex', 'flex-col'])

        swap.click()
        expect(classes('view')).toEqual(['flex'])
        expect(classes('edit')).toEqual(['flex-col', 'hidden'])
    })

    it('still takes a single id', () => {
        document.getElementById('one').click()
        expect(document.getElementById('edit').classList.contains('hidden')).toBe(false)
    })
})
