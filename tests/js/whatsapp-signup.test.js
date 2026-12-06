import { beforeEach, describe, expect, it, vi } from 'vitest'
import { init } from '../../resources/js/modules/whatsapp-signup.js'

/*
 * The WhatsApp setup's "Termine na janela da Meta" screen is CSS hanging off
 * `data-signup-open` on the flow's root, so what has to hold is the mark: on
 * when the popup is asked for, off whichever way it closes, and still on when
 * a slot re-render replaces the root while the popup is up.
 */
describe('the Meta window mark', () => {
    let finish

    const root = () => document.querySelector('[data-ak-wa-signup]')

    const render = () => {
        document.body.innerHTML = `
            <div data-ak-wa-signup='{"appId":"1","configId":"C","graphVersion":"v23.0","sessionUrl":"/s","finishUrl":"/f"}'>
                <button type="button" data-ak-wa-signup-start>Continuar com a Meta</button>
            </div>`
        init()
    }

    beforeEach(() => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">'
        globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{}', { status: 200 })))

        // The real SDK, as opposed to the loader's stub: no `__buffer`.
        window.FB = {
            init: vi.fn(),
            login: vi.fn((callback) => { finish = callback }),
        }

        render()
    })

    it('goes on when the popup is asked for', () => {
        document.querySelector('[data-ak-wa-signup-start]').click()

        expect(window.FB.login).toHaveBeenCalled()
        expect(root().dataset.signupOpen).toBe('true')
    })

    it('comes off when the popup closes with no code', () => {
        document.querySelector('[data-ak-wa-signup-start]').click()
        finish({})

        expect(root().dataset.signupOpen).toBe('false')
    })

    it('survives the root being re-rendered while the popup is up', () => {
        document.querySelector('[data-ak-wa-signup-start]').click()
        render()

        expect(root().dataset.signupOpen).toBe('true')

        finish({})
        expect(root().dataset.signupOpen).toBe('false')
    })
})
