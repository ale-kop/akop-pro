/*------------------------------------------------
    Select or clear every checkbox of a list at once

    `data-ak-check-all="field[]"` on the label of an x-forms.checkbox (the
    component puts its attributes on the label, not the input): ticking it
    ticks every `field[]` checkbox in the same form, and unticking it clears
    them. Ticking the boxes one by one keeps it honest the other way — ticked
    only while all of them are.

    Pure delegation: the triage list lives in #main-modal and is replaced
    whole every time the modal opens.
-------------------------------------------------*/

const boxes = (form, name) => [...form.querySelectorAll('input[type="checkbox"]')].filter((box) => box.name === name)

document.addEventListener('change', (e) => {
    const input = e.target
    if (!(input instanceof HTMLInputElement) || input.type !== 'checkbox' || !input.form) return

    const master = input.closest('[data-ak-check-all]')
    if (master) {
        boxes(input.form, master.dataset.akCheckAll).forEach((box) => { box.checked = input.checked })
        return
    }

    for (const label of input.form.querySelectorAll('[data-ak-check-all]')) {
        if (label.dataset.akCheckAll !== input.name) continue
        const all = boxes(input.form, input.name)
        label.querySelector('input').checked = all.length > 0 && all.every((box) => box.checked)
    }
})

export function init() {} // no-op — keeps globalModules interface
