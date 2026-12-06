import { afterEach, describe, expect, it } from 'vitest'
import '../../resources/js/modules/inline-edit.js'

/*
 * x-forms.inline-edit's two shapes besides plain text, as the agenda entry's
 * modal uses them: a date read as words ("Sexta-feira, 04/09") but stored as
 * 2026-09-04, and a paragraph where Enter is a new line.
 */
const mount = (control, value, text) => {
    document.body.innerHTML = `
        <div data-ak-inline-edit data-mode="display" data-placeholder="Sem data" data-empty="false">
            <form id="f">
                <span data-ak-inline-edit-display data-value="${value}">${text}</span>
                <span data-ak-inline-edit-editor>${control}</span>
                <button class="hidden" data-ak-inline-edit-submit></button>
                <span data-ak-inline-edit-error></span>
            </form>
        </div>`

    const saves = []
    document.querySelector('[data-ak-inline-edit-submit]').addEventListener('click', (e) => {
        e.preventDefault()
        saves.push(document.querySelector('[data-ak-inline-edit-input]').value)
    })

    return saves
}

const root = () => document.querySelector('[data-ak-inline-edit]')
const display = () => document.querySelector('[data-ak-inline-edit-display]')
const input = () => document.querySelector('[data-ak-inline-edit-input]')
const key = (name, extra = {}) => input().dispatchEvent(new KeyboardEvent('keydown', {key: name, bubbles: true, ...extra}))
const succeed = (detail) => document.querySelector('[data-ak-inline-edit-submit]')
    .dispatchEvent(new CustomEvent('ak:ajax-success', {bubbles: true, detail}))

afterEach(() => {
    document.body.innerHTML = ''
})

describe('a date edited in place', () => {
    const date = '<input type="date" name="due_date" value="2026-09-04" data-ak-inline-edit-input>'

    it('keeps its words when it is opened and left alone', () => {
        const saves = mount(date, '2026-09-04', 'Sexta-feira, 04/09')

        display().click()
        input().dispatchEvent(new FocusEvent('focusout', {bubbles: true}))

        expect(saves).toEqual([])
        expect(display().textContent).toBe('Sexta-feira, 04/09')
    })

    it('keeps its words when the edit is dropped', () => {
        mount(date, '2026-09-04', 'Sexta-feira, 04/09')

        display().click()
        input().value = '2026-09-02'
        key('Escape')

        expect(display().textContent).toBe('Sexta-feira, 04/09')
        expect(input().value).toBe('2026-09-04')
    })

    it('reads as the server says after a save', () => {
        const saves = mount(date, '2026-09-04', 'Sexta-feira, 04/09')

        display().click()
        input().value = '2026-09-02'
        key('Enter')
        succeed({inlineValue: '2026-09-02', inlineDisplay: 'Quarta-feira, 02/09'})

        expect(saves).toEqual(['2026-09-02'])
        expect(display().dataset.value).toBe('2026-09-02')
        expect(display().textContent).toBe('Quarta-feira, 02/09')
        expect(root().dataset.mode).toBe('display')
    })

    it('shows the placeholder once the day is cleared', () => {
        mount(date, '2026-09-04', 'Sexta-feira, 04/09')

        display().click()
        input().value = ''
        key('Enter')
        succeed({inlineValue: '', inlineDisplay: ''})

        expect(display().textContent).toBe('Sem data')
        expect(root().dataset.empty).toBe('true')
    })
})

describe('a paragraph edited in place', () => {
    const paragraph = '<textarea name="description" data-ak-inline-edit-input>Linha 1</textarea>'

    it('takes Enter as a new line, not a save', () => {
        const saves = mount(paragraph, 'Linha 1', 'Linha 1')

        display().click()
        input().value = 'Linha 1\nLinha 2'
        key('Enter')

        expect(saves).toEqual([])
        expect(root().dataset.mode).toBe('edit')
    })

    it('saves on Ctrl/⌘+Enter', () => {
        const saves = mount(paragraph, 'Linha 1', 'Linha 1')

        display().click()
        input().value = 'Linha 1\nLinha 2'
        key('Enter', {metaKey: true})

        expect(saves).toEqual(['Linha 1\nLinha 2'])
    })

    it('saves on leaving the field, and opens with the caret at the end', () => {
        const saves = mount(paragraph, 'Linha 1', 'Linha 1')

        display().click()
        expect(input().selectionStart).toBe('Linha 1'.length)

        input().value = 'Outra coisa'
        input().dispatchEvent(new FocusEvent('focusout', {bubbles: true}))

        expect(saves).toEqual(['Outra coisa'])
    })
})
