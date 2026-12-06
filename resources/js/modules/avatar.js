/*------------------------------------------------
    Avatar — local preview and removal

    Opening the file picker by clicking the circle doesn't pass through here:
    it is handled by the native <label> wrapping the input. This module covers
    only what HTML cannot do natively — rendering the preview of the chosen file
    and the remove button.

    State is tracked via `data-has-image` on [data-ak-avatar]; Tailwind's
    group-data-[…] variants react directly in Blade. No classList.toggle used.

    When the input carries `data-ak-auto-submit` (the component's
    `autoSubmitForm` prop), picking a photo submits the form through
    `auto-submit.js`, like any other control. Removing one is a click rather
    than a `change`, so that half stays here.


    Pure delegation — init() is a no-op, so calling initAllModules() again
    after a slot update won't duplicate any listeners.
-------------------------------------------------*/

const root = (el) => el.closest('[data-ak-avatar]')

document.addEventListener('click', (e) => {
    const clear = e.target.closest('[data-ak-avatar-clear]')
    if (!clear) return

    const container = root(clear)
    if (!container) return

    const input = container.querySelector('[data-ak-avatar-input]')
    const preview = container.querySelector('[data-ak-avatar-preview]')
    const flag = container.querySelector('[data-ak-avatar-remove-flag]')

    if (input) input.value = ''
    if (preview) preview.removeAttribute('src')
    if (flag) flag.value = '1'

    container.dataset.hasImage = 'false'

    if (input?.hasAttribute('data-ak-auto-submit')) input.form?.requestSubmit()
})

document.addEventListener('change', (e) => {
    const input = e.target.closest('[data-ak-avatar-input]')
    if (!input) return

    const container = root(input)
    const file = input.files && input.files[0]
    if (!container || !file) return

    const reader = new FileReader()
    reader.onload = (event) => {
        const preview = container.querySelector('[data-ak-avatar-preview]')
        if (preview) preview.src = event.target.result

        // Picking a file cancels an earlier "remove" that has not been saved yet
        // — otherwise the form would send a new image and a delete order together.
        const flag = container.querySelector('[data-ak-avatar-remove-flag]')
        if (flag) flag.value = ''

        container.dataset.hasImage = 'true'
    }
    reader.readAsDataURL(file)
})

export function init() {} // no-op — maintains globalModules interface
