import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

/*
 * The sign-in page polls until the handset answers. On a phone the tab is
 * frozen while the person is in WhatsApp, and an interval hands back its pile of
 * ticks at once on the way back: several polls with the same guest cookie, the
 * first signing in and the rest answering `expired` with the old cookie, so the
 * person ends up signed in and on the login page. These hold the shape that
 * stops it — one poll out at a time, and the first final answer is the last.
 */
describe('waiting for the WhatsApp sign-in', () => {
    let pending
    let location
    let module

    const json = (body) => new Response(JSON.stringify(body), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
    })

    // Each fetch stays out until the test answers it, the way a frozen tab's
    // request does.
    const answer = async (body) => {
        pending.shift().resolve(json(body))
        await vi.advanceTimersByTimeAsync(0)
    }

    const setVisibility = (state) => {
        Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })
        document.dispatchEvent(new Event('visibilitychange'))
    }

    const arrive = async () => {
        document.body.innerHTML = `
            <div data-ak-whatsapp-login="/login/whatsapp/status">
                <span data-ak-whatsapp-login-label>Esperando sua confirmação…</span>
            </div>`

        vi.resetModules()
        module = await import('../../resources/js/modules/whatsapp-login.js')
        module.init()
    }

    beforeEach(() => {
        vi.useFakeTimers()
        pending = []
        globalThis.fetch = vi.fn(() => new Promise((resolve, reject) => pending.push({ resolve, reject })))
        location = { href: 'https://akop.pro/login/whatsapp' }
        vi.stubGlobal('location', location)
        Object.defineProperty(window, 'location', { value: location, configurable: true })
    })

    afterEach(() => {
        // Stop this test's module, whose document listener outlives it.
        document.body.innerHTML = ''
        module?.init()
        setVisibility('visible')
        vi.useRealTimers()
        vi.unstubAllGlobals()
    })

    it('never sends a second poll while one is still out', async () => {
        await arrive()

        await vi.advanceTimersByTimeAsync(3000)
        expect(fetch).toHaveBeenCalledTimes(1)

        // A frozen tab coming back: the ticks it missed must not each leave.
        await vi.advanceTimersByTimeAsync(30000)
        setVisibility('visible')
        expect(fetch).toHaveBeenCalledTimes(1)

        await answer({ state: 'waiting' })
        await vi.advanceTimersByTimeAsync(3000)
        expect(fetch).toHaveBeenCalledTimes(2)
    })

    it('asks at once when the person comes back to the tab', async () => {
        await arrive()

        setVisibility('hidden')
        setVisibility('visible')

        expect(fetch).toHaveBeenCalledTimes(1)
    })

    it('follows the first final answer and asks nothing after it', async () => {
        await arrive()

        setVisibility('visible')
        await answer({ state: 'ready', redirect: '/4' })

        expect(location.href).toBe('/4')

        await vi.advanceTimersByTimeAsync(30000)
        setVisibility('visible')
        expect(fetch).toHaveBeenCalledTimes(1)
    })

    it('keeps asking after a dropped connection', async () => {
        await arrive()

        await vi.advanceTimersByTimeAsync(3000)
        pending.shift().reject(new TypeError('Failed to fetch'))
        await vi.advanceTimersByTimeAsync(0)

        await vi.advanceTimersByTimeAsync(3000)
        expect(fetch).toHaveBeenCalledTimes(2)
    })

    it('says the code expired and goes back to the login', async () => {
        await arrive()

        await vi.advanceTimersByTimeAsync(3000)
        await answer({ state: 'expired', redirect: '/login' })

        expect(location.href).toBe('/login')
        expect(document.querySelector('[data-ak-whatsapp-login-label]').textContent)
            .toBe('Este código expirou. Redirecionando…')
    })
})
