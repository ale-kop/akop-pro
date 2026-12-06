/*------------------------------------------------
    Inline-editable text (see x-forms.inline-edit) — click the display span to
    edit, Enter or leaving the field saves, Escape or the × reverts.

    There is no confirm button. Saving clicks a hidden submit button carrying
    the usual data-ak-ajax/data-ak-action, so validation, slots and the
    modal/side-panel message bar behave exactly as they do for any other form —
    the request goes down the same pipe it always did.

    The current value lives in the display span's `data-value`, never in its
    text: an empty field shows the container's `data-placeholder` instead, and
    reading that back as the value would put the word "Adicionar" into the
    input.

    Four things here are load-bearing and none of them is obvious:

    - **The × listens on `pointerdown`, not `click`.** Saving on blur means the
      input loses focus the instant the mouse goes down on the ×, so the save
      fires first and the click that was meant to cancel arrives after the
      record has already changed. The button would do the opposite of what it
      says, intermittently, depending on how fast the request came back.
    - **A blur that changed nothing sends nothing.** Opening a field and
      clicking away is not an edit; a request there costs a round trip and pops
      a toast for a save that saved nothing.
    - **A rejected value stays on screen.** The field comes back in edit mode
      with what was typed still in it and the server's own sentence underneath,
      because the alternative — reverting and letting a toast explain — throws
      away the thing the person has to correct.
    - **And it does not trap them there.** After a rejection, blurring again
      with the same text does nothing at all: no second request, no refocus. The
      field simply stays open and red until it is fixed, or Escape/× drops it.

    Success is detected via the `ak:ajax-success` event ajax-post.js fires on
    the button that triggered the request, failure via `ak:ajax-error`. The
    error listener cancels the event, which is what tells ajax-post to skip its
    "Atenção" modal: a field with its own message under it does not also need a
    dialog in the middle of the screen.

    A field with a mask (`mask` on the component, mask.js) is shown the way
    the mask writes it — "+55 (20) 99999-8888" for a stored "5520999998888" —
    and "changed nothing" compares the two in that same shape. Compared raw,
    the formatted input never equals the stored digits, and every blur would
    send a save.

    Two shapes besides plain text. **A date** (`type="date"`) is stored as
    2026-09-04 and shown as "Sexta-feira, 04/09": the component's `display` is the
    text, the server's `inlineDisplay` replaces it after a save, and reverting
    leaves the text alone rather than writing the raw value into it. A native
    date control has a width of its own (the picker), so it is not measured.
    **A multiline field** is a textarea that grows with its text: Enter is a
    new line there, so it saves on leaving the field or on Ctrl/⌘+Enter.

    Pure delegation — init() only formats the masked values the server
    rendered, so calling initAllModules() again after a slot update won't
    duplicate any listeners.
-------------------------------------------------*/

import {format} from './mask'

// The value as this field shows it: the stored value through the field's mask,
// or untouched when it has none.
const shown = (input, value) => format(value, input.dataset.akMask)

const root = (el) => el.closest('[data-ak-inline-edit]')

const parts = (container) => ({
    display: container?.querySelector('[data-ak-inline-edit-display]'),
    input: container?.querySelector('[data-ak-inline-edit-input]'),
    message: container?.querySelector('[data-ak-inline-edit-error]'),
    submit: container?.querySelector('[data-ak-inline-edit-submit]'),
})

/*  One mirror for the whole page, handed the input's own computed typography
    before every measurement — that is what lets a single span size a 25px
    heading and a 14px phone number without either knowing about the other. */
let mirror = null

function fit(input) {
    if (input.tagName === 'TEXTAREA') {
        input.style.height = 'auto'
        input.style.height = `${input.scrollHeight}px`

        return
    }

    if (input.type === 'date') {
        input.style.width = ''

        return
    }

    if (!mirror) {
        mirror = document.createElement('span')
        mirror.setAttribute('data-ak-inline-edit-mirror', '')
        document.body.appendChild(mirror)
    }

    const style = getComputedStyle(input)

    // Longhands rather than the `font` shorthand: `getComputedStyle().font`
    // resolves to an empty string whenever any longhand cannot be represented
    // in it, and an empty string here would silently measure the body font.
    mirror.style.fontFamily = style.fontFamily
    mirror.style.fontSize = style.fontSize
    mirror.style.fontWeight = style.fontWeight
    mirror.style.fontStyle = style.fontStyle
    mirror.style.letterSpacing = style.letterSpacing
    mirror.style.textTransform = style.textTransform

    mirror.textContent = input.value || input.placeholder || ' '

    // The extra pixel is for the caret, which sits past the last glyph and
    // would otherwise scroll the field by one character at the end of a word.
    input.style.width = `${Math.ceil(mirror.getBoundingClientRect().width) + 2}px`
}

function clearError(container) {
    delete container.dataset.error
    delete container.dataset.rejected
    const {message} = parts(container)
    if (message) message.textContent = ''
}

function enterEdit(container) {
    if (!container || container.dataset.mode === 'edit') return

    clearError(container)
    container.dataset.mode = 'edit'

    const {input} = parts(container)
    if (!input) return

    fit(input)
    input.focus()

    // A paragraph is added to, not replaced: the caret goes to its end.
    if (input.tagName === 'TEXTAREA') input.setSelectionRange(input.value.length, input.value.length)
    else input.select?.()
}

// `text` is what the field reads as when it is not the value itself (a date);
// without one the value is shown, through the mask when there is one.
function show(container, value, text) {
    const {display, input} = parts(container)
    if (!display || !input) return

    display.dataset.value = value
    display.textContent = value === '' ? (container.dataset.placeholder ?? '') : (text ?? shown(input, value))
    container.dataset.empty = value === '' ? 'true' : 'false'
    input.value = shown(input, value)

    clearError(container)
    delete container.dataset.pending
    container.dataset.mode = 'display'
}

// Back to what is stored, and to the words already on screen for it.
function revert(container) {
    if (!container) return
    const {display} = parts(container)
    show(container, display?.dataset.value ?? '', display?.textContent)
}

function commit(container) {
    if (!container || container.dataset.pending === 'true') return

    const {display, input, submit} = parts(container)
    if (!display || !input || !submit) return

    const value = input.value

    // Nothing changed, or the same text was already refused once. Either way
    // there is nothing for the server to be asked about again.
    if (value === shown(input, display.dataset.value ?? '')) {
        revert(container)

        return
    }

    if (value === container.dataset.rejected) return

    container.dataset.pending = 'true'
    submit.click()
}

document.addEventListener('click', (e) => {
    const display = e.target.closest('[data-ak-inline-edit-display]')
    if (display) enterEdit(root(display))
})

/*  Before the blur, deliberately. See the note at the top: on `click` the save
    has already gone out by the time this runs. */
document.addEventListener('pointerdown', (e) => {
    const cancel = e.target.closest('[data-ak-inline-edit-cancel]')
    if (!cancel) return

    // Keeps focus where it is, so the focusout handler below never sees this
    // as a blur worth saving.
    e.preventDefault()
    revert(root(cancel))
})

document.addEventListener('keydown', (e) => {
    // The display span is announced as a button, so it has to answer like one.
    const display = e.target.closest?.('[data-ak-inline-edit-display]')
    if (display && (e.key === 'Enter' || e.key === ' ')) {
        e.preventDefault()
        enterEdit(root(display))

        return
    }

    const input = e.target.closest?.('[data-ak-inline-edit-input]')
    if (!input) return

    // In a paragraph Enter is a new line; Ctrl/⌘+Enter is the save.
    if (e.key === 'Enter' && input.tagName === 'TEXTAREA' && !(e.ctrlKey || e.metaKey)) return

    if (e.key === 'Enter') {
        // The form would submit natively and reach the same place; taking it
        // over here is what puts Enter and blur through one path, with one
        // "did anything change?" check and one in-flight guard.
        e.preventDefault()
        commit(root(input))
    }

    if (e.key === 'Escape') {
        e.preventDefault()
        revert(root(input))
    }
})

/*  Typing is what makes a refused value worth sending again. */
document.addEventListener('input', (e) => {
    const input = e.target.closest?.('[data-ak-inline-edit-input]')
    if (!input) return

    const container = root(input)
    if (container?.dataset.error === 'true' && input.value !== container.dataset.rejected) {
        clearError(container)
    }

    fit(input)
})

document.addEventListener('focusout', (e) => {
    const input = e.target.closest?.('[data-ak-inline-edit-input]')
    if (!input) return

    const container = root(input)
    if (container?.dataset.mode === 'edit') commit(container)
})

document.addEventListener('ak:ajax-success', (e) => {
    const submit = e.target.closest?.('[data-ak-inline-edit-submit]')
    if (!submit) return

    const container = root(submit)
    const {input} = parts(container)
    if (!input) return

    // What the server actually stored, which is not always what was typed —
    // a phone number is saved as digits however it was written.
    const stored = e.detail?.inlineValue
    const text = e.detail?.inlineDisplay
    show(container, typeof stored === 'string' ? stored : input.value, typeof text === 'string' ? text : undefined)
})

document.addEventListener('ak:ajax-error', (e) => {
    const submit = e.target.closest?.('[data-ak-inline-edit-submit]')
    if (!submit) return

    const container = root(submit)
    const {input, message} = parts(container)
    if (!input) return

    // Cancelling is what suppresses ajax-post's modal. The field says what is
    // wrong, in the same place the wrong value is.
    e.preventDefault()

    delete container.dataset.pending
    container.dataset.mode = 'edit'
    container.dataset.error = 'true'
    container.dataset.rejected = input.value

    if (message) message.textContent = e.detail?.message ?? 'Não foi possível salvar.'

    fit(input)
    input.focus()
})

export function init() {
    document.querySelectorAll('[data-ak-inline-edit]').forEach((container) => {
        const {display, input} = parts(container)
        if (!display || !input?.dataset.akMask || !display.dataset.value) return

        display.textContent = shown(input, display.dataset.value)
    })
}
