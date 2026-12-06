/*
    Submits the enclosing form the moment a control changes, for the case where
    the control *is* the whole form — a lone switch, a lone select. A "Salvar"
    button under a single toggle asks the person to confirm something they have
    already decided.

    `requestSubmit()` and not `submit()`: only the former fires the `submit`
    event, which is what `ajax-post.js` is listening for. `submit()` would do a
    native full-page POST and lose the AJAX response entirely.

    The one copy. `avatar.js` and `org-logo.js` each used to carry their own
    for a file input; both now put `data-ak-auto-submit` on the input instead.
    A file input with nothing in it is skipped: cancelling the picker can fire
    `change` with the selection cleared, and that is not a request to upload.
*/
document.addEventListener('change', (e) => {
    const control = e.target.closest('[data-ak-auto-submit]')
    if (!control) return
    if (control.type === 'file' && !control.files?.length) return

    control.form?.requestSubmit()
})

// No-op — delegation is registered at module load above.
export function init() {}
