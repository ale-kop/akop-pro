// Form controls — micro-behaviors of the x-forms.* components.
// Gathers stepper, tag-toggle and file dropzone (all pure event delegation).
// Module-level listeners → init() is a no-op.

/* ----------------------------- Stepper ------------------------------ */
// <x-forms.stepper> — the +/- buttons adjust the input respecting min/max/step.
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-ak-stepper] [data-step-inc], [data-ak-stepper] [data-step-dec]')
    if (!btn) return

    const root = btn.closest('[data-ak-stepper]')
    const input = root.querySelector('[data-step-val]')
    if (!input) return

    const step = parseInt(root.dataset.step || '1', 10)
    const min = root.dataset.min !== undefined ? parseInt(root.dataset.min, 10) : null
    const max = root.dataset.max !== undefined ? parseInt(root.dataset.max, 10) : null
    const dir = btn.hasAttribute('data-step-inc') ? 1 : -1

    let n = parseInt(input.value, 10)
    if (isNaN(n)) n = 0
    n += dir * step
    if (min !== null) n = Math.max(min, n)
    if (max !== null) n = Math.min(max, n)
    input.value = n
    input.dispatchEvent(new Event('change', { bubbles: true }))
})

/* --------------------------- Tag toggle ----------------------------- */
// <x-forms.tag-toggle> — alterna data-selected / aria-pressed e sincroniza inputs hidden.
function syncTagInputs(root) {
    const holder = root.querySelector('[data-tag-inputs]')
    if (!holder) return
    const name = root.querySelector('[data-name]')?.dataset.name
    if (!name) return
    holder.innerHTML = ''
    root.querySelectorAll('[data-selected="true"][data-value]').forEach((tag) => {
        const input = document.createElement('input')
        input.type = 'hidden'
        input.name = `${name}[]`
        input.value = tag.dataset.value
        holder.appendChild(input)
    })
}

document.addEventListener('click', (e) => {
    const tag = e.target.closest('[data-ak-tag-toggle] [data-selected]')
    if (!tag) return
    e.preventDefault()
    const on = tag.dataset.selected !== 'true'
    tag.dataset.selected = on ? 'true' : 'false'
    tag.setAttribute('aria-pressed', on ? 'true' : 'false')
    syncTagInputs(tag.closest('[data-ak-tag-toggle]'))
})

/* --------------------------- Segmented ------------------------------ */
// <x-forms.segmented> — toggles aria-selected on the clicked tab and syncs the hidden input.
function syncSegmentedInput(root) {
    const holder = root.querySelector('[data-segmented-input]')
    const name = root.dataset.name
    if (!holder || !name) return
    holder.innerHTML = ''
    const active = root.querySelector('[role="tab"][aria-selected="true"]')
    if (!active) return
    const input = document.createElement('input')
    input.type = 'hidden'
    input.name = name
    input.value = active.dataset.value ?? ''
    holder.appendChild(input)
}

document.addEventListener('click', (e) => {
    const tab = e.target.closest('[data-ak-segmented] [role="tab"]')
    if (!tab) return
    const root = tab.closest('[data-ak-segmented]')
    root.querySelectorAll('[role="tab"]').forEach((t) => {
        t.setAttribute('aria-selected', t === tab ? 'true' : 'false')
    })
    syncSegmentedInput(root)
    root.dispatchEvent(new CustomEvent('segmented:change', {
        detail: { value: tab.dataset.value },
        bubbles: true,
    }))
})

/* --------------------------- File dropzone -------------------------- */
// <x-forms.file> — shows the selected file's name and handles drag & drop.
function setDropName(root, name) {
    const textEl = root.querySelector('[data-dz-text]')
    if (!textEl) return
    // Built as nodes: the name is whatever the file was called, and a name is
    // text, never markup.
    const bold = (text) => Object.assign(document.createElement('b'), {textContent: text})

    textEl.replaceChildren(...(name
        ? [bold(name)]
        : [`${textEl.dataset.default || 'Arraste um arquivo ou'} `, bold('procure')]))
}

document.addEventListener('change', (e) => {
    const input = e.target.closest('[data-ak-dropzone] [data-dz-input]')
    if (!input) return
    const root = input.closest('[data-ak-dropzone]')
    setDropName(root, input.files && input.files[0] ? input.files[0].name : '')
})

;['dragover', 'dragenter'].forEach((ev) => {
    document.addEventListener(ev, (e) => {
        const root = e.target.closest('[data-ak-dropzone]')
        if (!root) return
        e.preventDefault()
        root.dataset.dragover = 'true'
    })
})

;['dragleave', 'drop'].forEach((ev) => {
    document.addEventListener(ev, (e) => {
        const root = e.target.closest('[data-ak-dropzone]')
        if (!root) return
        e.preventDefault()
        delete root.dataset.dragover
        if (ev === 'drop' && e.dataTransfer && e.dataTransfer.files.length) {
            const input = root.querySelector('[data-dz-input]')
            if (input) {
                input.files = e.dataTransfer.files
                setDropName(root, e.dataTransfer.files[0].name)
                input.dispatchEvent(new Event('change', { bubbles: true }))
            }
        }
    })
})

export function init() {} // no-op — listeners em nível de módulo
