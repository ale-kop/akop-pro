/*------------------------------------------------
    Copy a value to the clipboard

    For the join link, which exists to be pasted somewhere else — a group chat,
    an e-mail, a message to one new salesperson. Selecting a long code by hand
    on a phone is where that goes wrong.

    A delegated listener rather than per-element binding: the card is an
    updatable slot, so the button is replaced whole every time the link is
    rotated, and anything bound to the old node would rotate away with it.

    `navigator.clipboard` needs a secure context. Over plain HTTP it is simply
    absent, so the fallback keeps the button honest instead of failing silently
    on somebody's local environment.

    `data-ak-copy-message` answers with a message bar instead of relabelling
    the trigger — inline in an open modal, a toast otherwise, the way an AJAX
    response's message goes. The linked-device code needs it twice over: the
    code itself is a trigger, and relabelling it would wipe its letters; and
    the screen is re-rendered by the poll every three seconds, so a label
    flashed on a button can vanish before it is read, while the bar lives
    outside the slot.
-------------------------------------------------*/

import Toast from './toast'
import {showInline} from './inline-message'

// The label, not the trigger: on an x-forms.button, replacing the trigger's
// own text would wipe its spinner and `data-label` span along with the words,
// and the button would come back from "Copiado!" as bare text.
const flash = (trigger, message) => {
    const label = trigger.querySelector('[data-label]') ?? trigger
    const original = trigger.dataset.akCopyLabel ?? label.textContent

    trigger.dataset.akCopyLabel = original
    label.textContent = message

    setTimeout(() => { label.textContent = original }, 1500)
}

const legacyCopy = (text) => {
    const field = document.createElement('textarea')

    field.value = text
    field.setAttribute('readonly', '')
    field.style.position = 'fixed'
    field.style.opacity = '0'

    document.body.appendChild(field)
    field.select()

    try {
        return document.execCommand('copy')
    } catch {
        return false
    } finally {
        document.body.removeChild(field)
    }
}

const copy = async (text) => {
    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text)

            return true
        } catch {
            // Permission refused, or a non-secure context the feature-detect
            // did not catch. Fall through rather than telling the person it
            // worked.
        }
    }

    return legacyCopy(text)
}

document.addEventListener('click', async (e) => {
    const trigger = e.target.closest('[data-ak-copy-text]')

    if (!trigger) return

    const text = trigger.dataset.akCopyText

    if (!text) return

    const copied = await copy(text)
    const message = trigger.dataset.akCopyMessage

    if (message) {
        const params = copied
            ? {content: message, type: 'success'}
            : {content: 'Não foi possível copiar. Copie manualmente.', type: 'warning'}

        if (!showInline(params)) Toast.open(params)

        return
    }

    flash(trigger, copied ? 'Copiado!' : 'Copie manualmente')
})

export function init() {
    // Nothing per-render: the listener above is delegated and registered once,
    // which is what survives the slot being swapped.
}
