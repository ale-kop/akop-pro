// Smart select — single and multiple, with built-in search and keyboard support.
// Pure event delegation (module-level listeners). init() only does the initial
// paint (display + hidden inputs) once per root, through a WeakSet.
//
// DOM contract (emitted by <x-forms.smart-select>):
//   [data-ak-smart-select] (group/ss)         → root; data-multiple, data-name, data-placeholder, data-open
//     [data-ss-trigger]                        → button that opens/closes the panel
//       [data-ss-display]                      → placeholder | label (single) | chips (multiple)
//       [data-ss-chevron]                      → chevron
//     [data-ss-panel]                          → popover
//       [data-ss-search]                       → search input
//       [data-ss-list]                         → list (role=listbox)
//         [data-ss-option] (data-value/-label, aria-selected, [data-ss-active]) → option
//           [data-ss-searchable]               → searchable text
//       [data-ss-empty]                        → "nothing found" message
//     [data-ss-inputs]                         → synced hidden inputs
//     <template data-ss-chip-template>         → chip template (multiple)

import { str2Slug } from './string-helpers'

const initialized = new WeakSet()

function slug(value) {
    return str2Slug(String(value).toLowerCase(), { delimiter: ' ' })
}

function isMultiple(root) {
    return root.hasAttribute('data-multiple')
}

function selectedOptions(root) {
    return [...root.querySelectorAll('[data-ss-option][aria-selected="true"]')]
}

function openPanel(root) {
    root.dataset.open = 'true'
    root.querySelector('[data-ss-trigger]')?.setAttribute('aria-expanded', 'true')
    const search = root.querySelector('[data-ss-search]')
    if (search) {
        search.value = ''
        filter(root, '')
        requestAnimationFrame(() => search.focus())
    }
    clearActive(root)
}

function closePanel(root) {
    root.dataset.open = 'false'
    root.querySelector('[data-ss-trigger]')?.setAttribute('aria-expanded', 'false')
    clearActive(root)
}

function togglePanel(root) {
    root.dataset.open === 'true' ? closePanel(root) : openPanel(root)
}

function filter(root, term) {
    const words = slug(term).split(' ').filter((word) => word.length >= 1)
    let found = 0
    root.querySelectorAll('[data-ss-option]').forEach((option) => {
        const haystack = slug(option.dataset.label || option.textContent)
        const match = words.every((word) => haystack.includes(word))
        option.classList.toggle('hidden', !match)
        if (match) found++
    })
    root.querySelector('[data-ss-empty]')?.classList.toggle('hidden', found > 0)
}

function syncInputs(root) {
    const holder = root.querySelector('[data-ss-inputs]')
    const name = root.dataset.name
    if (!holder || !name) return
    holder.innerHTML = ''
    const multiple = isMultiple(root)
    selectedOptions(root).forEach((option) => {
        const input = document.createElement('input')
        input.type = 'hidden'
        input.name = multiple ? `${name}[]` : name
        input.value = option.dataset.value ?? ''
        holder.appendChild(input)
    })
}

function renderDisplay(root) {
    const display = root.querySelector('[data-ss-display]')
    if (!display) return

    const selected = selectedOptions(root)
    const placeholder = root.dataset.placeholder || ''

    if (!isMultiple(root)) {
        display.dataset.placeholder = selected.length ? 'false' : 'true'
        display.textContent = selected.length ? (selected[0].dataset.label || '') : placeholder
        return
    }

    if (!selected.length) {
        display.dataset.placeholder = 'true'
        display.textContent = placeholder
        return
    }

    display.dataset.placeholder = 'false'
    display.replaceChildren()
    const template = root.querySelector('[data-ss-chip-template]')
    selected.forEach((option) => {
        if (!template) return
        const chip = template.content.firstElementChild.cloneNode(true)
        chip.querySelector('[data-ss-chip-label]').textContent = option.dataset.label || ''
        chip.querySelector('[data-ss-chip-remove]').dataset.value = option.dataset.value ?? ''
        display.appendChild(chip)
    })
}

function selectOption(root, option) {
    if (isMultiple(root)) {
        const on = option.getAttribute('aria-selected') !== 'true'
        option.setAttribute('aria-selected', on ? 'true' : 'false')
        renderDisplay(root)
        syncInputs(root)
        root.querySelector('[data-ss-search]')?.focus()
        return
    }

    root.querySelectorAll('[data-ss-option]').forEach((candidate) => {
        candidate.setAttribute('aria-selected', candidate === option ? 'true' : 'false')
    })
    renderDisplay(root)
    syncInputs(root)
    closePanel(root)
    root.querySelector('[data-ss-trigger]')?.focus()
}

function deselectValue(root, value) {
    const option = root.querySelector(`[data-ss-option][data-value="${CSS.escape(value)}"]`)
    if (!option) return
    option.setAttribute('aria-selected', 'false')
    renderDisplay(root)
    syncInputs(root)
}

/* -------------------------- keyboard navigation ------------------------- */
function visibleOptions(root) {
    return [...root.querySelectorAll('[data-ss-option]')].filter((option) => !option.classList.contains('hidden'))
}

function clearActive(root) {
    root.querySelectorAll('[data-ss-option][data-ss-active]').forEach((option) => {
        delete option.dataset.ssActive
    })
}

function moveActive(root, direction) {
    const options = visibleOptions(root)
    if (!options.length) return
    const current = options.findIndex((option) => 'ssActive' in option.dataset)
    clearActive(root)
    const next = current === -1
        ? (direction > 0 ? 0 : options.length - 1)
        : (current + direction + options.length) % options.length
    options[next].dataset.ssActive = 'true'
    options[next].scrollIntoView({ block: 'nearest' })
}

/* ----------------------------- delegação ------------------------------ */
document.addEventListener('click', (event) => {
    const interactedRoot = event.target.closest('[data-ak-smart-select]')

    // Closes any open select whose click landed outside it.
    document.querySelectorAll('[data-ak-smart-select][data-open="true"]').forEach((root) => {
        if (root !== interactedRoot) closePanel(root)
    })

    if (!interactedRoot) return

    const chipRemove = event.target.closest('[data-ss-chip-remove]')
    if (chipRemove) {
        event.preventDefault()
        event.stopPropagation()
        deselectValue(interactedRoot, chipRemove.dataset.value ?? '')
        return
    }

    const option = event.target.closest('[data-ss-option]')
    if (option) {
        selectOption(interactedRoot, option)
        return
    }

    // Clicks inside the panel (e.g. on the search input) neither close nor toggle.
    if (event.target.closest('[data-ss-panel]')) return

    if (event.target.closest('[data-ss-trigger]')) {
        togglePanel(interactedRoot)
    }
})

document.addEventListener('keyup', (event) => {
    const search = event.target.closest('[data-ss-search]')
    if (!search) return
    filter(search.closest('[data-ak-smart-select]'), search.value)
})

document.addEventListener('keydown', (event) => {
    const root = event.target.closest('[data-ak-smart-select]')
    if (!root) return

    if (event.key === 'Escape' && root.dataset.open === 'true') {
        event.preventDefault()
        closePanel(root)
        root.querySelector('[data-ss-trigger]')?.focus()
        return
    }

    const onTrigger = event.target.closest('[data-ss-trigger]')
    if (onTrigger && (event.key === 'Enter' || event.key === ' ')) {
        event.preventDefault()
        togglePanel(root)
        return
    }

    const search = event.target.closest('[data-ss-search]')
    if (!search) return

    if (event.key === 'ArrowDown') {
        event.preventDefault()
        moveActive(root, 1)
    } else if (event.key === 'ArrowUp') {
        event.preventDefault()
        moveActive(root, -1)
    } else if (event.key === 'Enter') {
        event.preventDefault()
        const active = root.querySelector('[data-ss-option][data-ss-active]')
        if (active) selectOption(root, active)
    } else if (event.key === 'Backspace' && search.value === '' && isMultiple(root)) {
        const selected = selectedOptions(root)
        const last = selected[selected.length - 1]
        if (last) deselectValue(root, last.dataset.value ?? '')
    }
})

// Initial paint: builds the display (chips) + inputs from the server-rendered state.
export function init() {
    document.querySelectorAll('[data-ak-smart-select]').forEach((root) => {
        if (initialized.has(root)) return
        initialized.add(root)
        renderDisplay(root)
        syncInputs(root)
    })
}
