import {loadContent, reportLoadFailure} from './ajax'

// Global delegation for [data-close] inside any <dialog>. This is the only
// close handler a button gets: `loadFromURLAndOpen` used to also bind one to
// every [data-close] it loaded, so each click closed the modal twice and every
// reopening added another listener.
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-close]')
    if (!btn) return
    const dialog = btn.closest('dialog')
    if (dialog) Modal.close(dialog.id)
})

// [data-ak-modal-open="modal-id"] + [data-ak-modal-url="..."] — same naming as
// the side panel's data-ak-panel-open/data-ak-panel-url.
document.addEventListener('click', (e) => {
    const trigger = e.target.closest('[data-ak-modal-open]')
    if (!trigger) return
    Modal.loadFromURLAndOpen(trigger.dataset.akModalOpen, trigger.dataset.akModalUrl)
})

// [data-ak-modal-autoopen] on one of those triggers opens it as the page
// arrives — the WhatsApp setup on a person's first visit to their home. Once
// per page load, never from `init()`: a slot re-render that carried the
// attribute again would reopen the modal over the step somebody is on. The
// server already stops sending it after the first visit; this is the second
// half of that, not a substitute for it.
const openOnArrival = () => {
    const trigger = document.querySelector('[data-ak-modal-autoopen][data-ak-modal-open]')
    if (trigger) Modal.loadFromURLAndOpen(trigger.dataset.akModalOpen, trigger.dataset.akModalUrl)
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', openOnArrival, {once: true})
} else {
    queueMicrotask(openOnArrival)
}

// Escape. `cancel` does not bubble, hence the capture on the document: one
// listener for every dialog, instead of one more added on each `open()`.
document.addEventListener('cancel', (e) => {
    const dialog = e.target
    if (!(dialog instanceof HTMLDialogElement)) return

    e.preventDefault()
    if (dialog.dataset.closeOnEsc !== 'false') Modal.close(dialog.id)
}, true)

// Pending closes, so a dialog reopened during the 200ms closing animation is
// not shut by the close that was already on its way.
const closing = new Map()
const requests = new Map()

export default window.Modal = {
    async loadFromURLAndOpen(modalId, url, closeOnEsc = true) {

        if (!modalId || !url) return

        let modal = document.getElementById(modalId) || null

        if (modal === null) {
            return false
        }

        // Start from the loading dots, never from whatever the last modal left.
        modal.querySelector('[data-content]').innerHTML = ''
        modal.querySelector('[data-loading]').classList.remove('hidden')

        Modal.open(modal.id, closeOnEsc)

        // Only the latest request may fill the modal: a slow first answer
        // must not land on top of the second one somebody asked for.
        const request = (requests.get(modal) ?? 0) + 1
        requests.set(modal, request)

        try {
            const content = await loadContent(url)

            if (requests.get(modal) !== request || !modal.open) return

            modal.querySelector('[data-loading]').classList.add('hidden')
            // HTML on purpose — a rendered Blade view, and the one place a
            // response is parsed as markup. Its <script> tags are not run:
            // the server's response is never executed as code on the client.
            modal.querySelector('[data-content]').innerHTML = content
            initAllModules()
        } catch (error) {
            if (requests.get(modal) !== request) return

            Modal.close(modal.id)
            await reportLoadFailure(error)
        }

        modal.scrollTop = 0
    },

    loadAlert(params) {

        if (params.content || params.title) {

            let modal = document.getElementById('alert-modal') || null

            if (modal === null) {
                return false
            }

            // textContent and not innerHTML — same reasoning as in toast.js:
            // these params carry server-assembled text built from user data, so
            // parsing them as markup turns a name or an e-mail into an
            // injection point. Content that really is HTML arrives through
            // `loadFromURLAndOpen` instead, where it is a rendered Blade view.
            const title = modal.querySelector('[data-title]')
            title.classList.toggle('hidden', !params.title)
            title.textContent = params.title || ''

            const content = modal.querySelector('[data-content]')
            content.classList.toggle('hidden', !params.content)
            content.textContent = params.content || ''

            let possibleTypes = ['success', 'error', 'warning', 'info']

            possibleTypes.forEach(typeValue => {
                modal.querySelector('[data-icon-' + typeValue + ']').classList.toggle('hidden', typeValue !== params.type)
            })

            Modal.open(modal.id)

            /*
             * A `params.timerToClose` branch used to sit here, calling
             * `Modal.resumeTimer(modal, timerToClose)` — a bare identifier that
             * exists nowhere in this scope. Modules are strict mode, so any
             * caller passing that option got a ReferenceError instead of a
             * self-closing alert; it never fired only because nothing in the app
             * has ever passed it.
             *
             * Removed rather than repaired, along with `resumeTimer` itself. The
             * one-character fix would have revived a countdown that was also
             * wrong underneath: it read its argument as seconds, multiplied into
             * milliseconds, then decremented 100 of them per 150ms tick — so an
             * alert asked to close in 5s took 7.5s, and `#alert-modal` has no
             * `[data-timeout-bar]` for it to animate in the first place. An
             * auto-closing alert is a toast; that is what `Toast.open` is for.
             */

            // `once`: the alert is one element reused for every message, so a
            // listener left behind would run again when a later, unrelated
            // alert is closed.
            if (params.onClose) {
                modal.addEventListener('close', params.onClose, {once: true})
            }

        }
    },

    open(modalId, closeOnEsc = true) {
        let modal = document.getElementById(modalId) || null

        if (modal === null) return false

        clearTimeout(closing.get(modal))
        closing.delete(modal)

        modal.dataset.closeOnEsc = String(closeOnEsc)
        modal.removeAttribute('data-state')
        if (!modal.open) modal.showModal()

        document.body.classList.add('overflow-y-hidden')
    },

    close(modalId) {
        let modal = document.getElementById(modalId) || null

        if (modal === null || closing.has(modal)) return false

        modal.setAttribute('data-state', 'closing')

        closing.set(modal, setTimeout(() => {
            closing.delete(modal)

            if (modal.querySelector('[data-content]'))
                modal.querySelector('[data-content]').innerHTML = ''

            if (modal.querySelector('[data-loading]'))
                modal.querySelector('[data-loading]').classList.remove('hidden')

            modal.close();
            document.body.classList.remove('overflow-y-hidden')
        }, 200));

    },
}
