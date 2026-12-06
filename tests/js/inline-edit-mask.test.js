import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { init } from '../../resources/js/modules/inline-edit.js'
import '../../resources/js/modules/mask.js'

/*
 * x-forms.inline-edit with a mask. The stored value is digits ("5511…") and
 * the field shows "+55 (20) …", so "did anything change?" has to compare the
 * two in the same shape — compared raw, they never match, and opening the
 * field and leaving it would send a save every time.
 */
describe('a masked inline edit', () => {
    let saves

    beforeEach(() => {
        document.body.innerHTML = `
            <div data-ak-inline-edit data-mode="display" data-placeholder="Adicionar" data-empty="false">
                <form id="f">
                    <span data-ak-inline-edit-display data-value="5520999998888">5520999998888</span>
                    <span data-ak-inline-edit-editor>
                        <input name="whatsapp_number" value="5520999998888" data-ak-inline-edit-input data-ak-mask="whatsapp">
                    </span>
                    <button class="hidden" data-ak-inline-edit-submit></button>
                    <span data-ak-inline-edit-error></span>
                </form>
            </div>`

        saves = 0
        document.querySelector('[data-ak-inline-edit-submit]').addEventListener('click', (e) => {
            e.preventDefault()
            saves++
        })

        init()
    })

    afterEach(() => {
        document.body.innerHTML = ''
    })

    const display = () => document.querySelector('[data-ak-inline-edit-display]')
    const input = () => document.querySelector('[data-ak-inline-edit-input]')
    const press = (key) => input().dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }))

    const edit = () => {
        display().click()
        input().value = '+55 (20) 99999-8888'
    }

    it('shows the stored value through the mask, keeping the stored one as the value', () => {
        expect(display().textContent).toBe('+55 (20) 99999-8888')
        expect(display().dataset.value).toBe('5520999998888')
    })

    it('sends nothing when the field is left as it was', () => {
        edit()
        press('Enter')

        expect(saves).toBe(0)
        expect(document.querySelector('[data-ak-inline-edit]').dataset.mode).toBe('display')
    })

    it('saves a number that did change', () => {
        edit()
        input().value = '+55 (20) 98888-7777'
        press('Enter')

        expect(saves).toBe(1)
    })

    it('shows what the server stored, through the mask, after a save', () => {
        edit()
        input().value = '+55 (20) 98888-7777'
        press('Enter')

        document.querySelector('[data-ak-inline-edit-submit]').dispatchEvent(
            new CustomEvent('ak:ajax-success', { bubbles: true, detail: { inlineValue: '5520988887777' } }),
        )

        expect(display().textContent).toBe('+55 (20) 98888-7777')
        expect(display().dataset.value).toBe('5520988887777')
        expect(input().value).toBe('+55 (20) 98888-7777')
    })
})
