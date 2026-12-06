import { afterEach, describe, expect, it } from 'vitest'
import { format, init } from '../../resources/js/modules/mask.js'

describe('format', () => {
    it.each([
        // phone: ten digits until an eleventh arrives
        ['20999998888', 'phone', '(20) 99999-8888'],
        ['2033334444', 'phone', '(20) 3333-4444'],
        ['1', 'phone', '(1'],
        ['209', 'phone', '(20) 9'],

        // whatsapp keeps the country code, and never cuts a foreign number
        ['5520999998888', 'whatsapp', '+55 (20) 99999-8888'],
        ['552033334444', 'whatsapp', '+55 (20) 3333-4444'],
        ['+55 20 98123-4567', 'whatsapp', '+55 (20) 98123-4567'],
        ['447911123456789', 'whatsapp', '+447911123456789'],

        ['12345678909', 'cpf', '123.456.789-09'],
        ['123', 'cpf', '123'],
        ['abc123', 'cpf', '123'],

        ['12345678000190', 'cnpj', '12.345.678/0001-90'],
        ['12.345.678/0001-90', 'cnpj', '12.345.678/0001-90'],
        ['1', 'cnpj', '1'],
        ['12', 'cnpj', '12'],

        ['12345678909', 'document', '123.456.789-09'],
        ['123456789091', 'document', '12.345.678/9091'],

        ['01310100', 'cep', '01310-100'],
        ['31122026', 'date', '31/12/2026'],
        ['1430', 'time', '14:30'],

        // money fills from the right, like a till
        ['123456', 'money', '1.234,56'],
        ['5', 'money', '0,05'],
        ['000', 'money', '0,00'],
        ['', 'money', ''],

        // a pattern of its own
        ['123456789012', '9999 9999 9999', '1234 5678 9012'],
        ['50', '99%', '50%'],
        ['5', '99%', '5'],

        ['hello', null, 'hello'],
    ])('%s as %s → %s', (value, mask, expected) => {
        expect(format(value, mask)).toBe(expected)
    })

    /*
     * Receita Federal's alphanumeric CNPJ, issued since 2026: letters in the
     * first twelve positions, digits only in the two check positions. Same
     * rule as App\Support\Cnpj — a digits-only mask would strip a new
     * registration's letters before the server ever saw them.
     */
    it.each([
        ['12ABC34501DE35', '12.ABC.345/01DE-35'],
        ['12abc34501de35', '12.ABC.345/01DE-35'],
        ['12.ABC.345/01DE-35', '12.ABC.345/01DE-35'],
        ['12ABC34501DEXY35', '12.ABC.345/01DE-35'],
    ])('takes the alphanumeric CNPJ %s', (value, expected) => {
        expect(format(value, 'cnpj')).toBe(expected)
    })

    it('switches a document to CNPJ on the first letter', () => {
        expect(format('12A', 'document')).toBe('12.A')
    })
})

describe('typing', () => {
    afterEach(() => {
        document.body.innerHTML = ''
    })

    const field = (mask, value = '') => {
        document.body.innerHTML = `<input data-ak-mask="${mask}">`
        const input = document.querySelector('input')
        input.focus()
        input.value = value

        return input
    }

    // What the browser does on a keystroke or a paste: the new text is
    // already in the field, the caret after it, and then `input` fires.
    const type = (input, value, caret = value.length) => {
        input.value = value
        input.setSelectionRange(caret, caret)
        input.dispatchEvent(new InputEvent('input', { bubbles: true }))
    }

    // Backspace/Delete before the browser acts. Returns whether the module
    // took the key over.
    const remove = (input, caret, inputType) => {
        input.setSelectionRange(caret, caret)

        return !input.dispatchEvent(new InputEvent('beforeinput', { bubbles: true, cancelable: true, inputType }))
    }

    it('reformats a digit typed in the middle and keeps the caret after it', () => {
        const input = field('phone')

        type(input, '(20) 99999-8888'.slice(0, 6) + '9' + '999-8888', 7)

        expect(input.value).toBe('(20) 99999-8888')
        expect(input.selectionStart).toBe(7)
    })

    it('formats a pasted number and leaves the caret at the end', () => {
        const input = field('whatsapp')

        type(input, '+55 20 98123-4567')

        expect(input.value).toBe('+55 (20) 98123-4567')
        expect(input.selectionStart).toBe(input.value.length)
    })

    /*
     * Without this the browser deletes the "-", the mask puts it straight
     * back, and the key appears to do nothing.
     */
    it('takes Backspace after a literal as the digit before it', () => {
        const input = field('phone', '(20) 99999-8888')

        expect(remove(input, 11, 'deleteContentBackward')).toBe(true)
        expect(input.value).toBe('(20) 9999-8888')
        expect(input.selectionStart).toBe(9)
    })

    it('takes Delete before a literal as the digit after it', () => {
        const input = field('cpf', '123.456.789-09')

        expect(remove(input, 3, 'deleteContentForward')).toBe(true)
        expect(input.value).toBe('123.567.890-9')
        expect(input.selectionStart).toBe(3)
    })

    it('leaves Backspace on a digit to the browser', () => {
        const input = field('cpf', '123.456.789-09')

        expect(remove(input, 6, 'deleteContentBackward')).toBe(false)
        expect(input.value).toBe('123.456.789-09')
    })

    it('takes Backspace after a literal in an alphanumeric CNPJ', () => {
        const input = field('cnpj', '12.ABC.345/01DE-35')

        remove(input, 11, 'deleteContentBackward')

        expect(input.value).toBe('12.ABC.340/1DE3-5')
    })
})

describe('init', () => {
    afterEach(() => {
        document.body.innerHTML = ''
    })

    it('formats what the server rendered and picks the keypad', () => {
        document.body.innerHTML = `
            <input id="whatsapp" data-ak-mask="whatsapp" value="5520999998888">
            <input id="cnpj" data-ak-mask="cnpj" value="12ABC34501DE35">
            <input id="cpf" data-ak-mask="cpf" inputmode="text">`

        init()

        expect(document.getElementById('whatsapp').value).toBe('+55 (20) 99999-8888')
        expect(document.getElementById('whatsapp').getAttribute('inputmode')).toBe('tel')

        // A CNPJ may carry letters, so it keeps the full keyboard.
        expect(document.getElementById('cnpj').value).toBe('12.ABC.345/01DE-35')
        expect(document.getElementById('cnpj').getAttribute('inputmode')).toBe('text')

        // An inputmode the markup chose is left alone.
        expect(document.getElementById('cpf').getAttribute('inputmode')).toBe('text')
    })

    it('leaves the field somebody is typing in alone', () => {
        document.body.innerHTML = '<input data-ak-mask="phone" value="11999">'
        const input = document.querySelector('input')
        input.focus()

        init()

        expect(input.value).toBe('11999')
    })
})
