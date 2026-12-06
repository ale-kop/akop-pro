import * as ajaxModule from './ajax'
import {updateSlots} from './ajax-slot'

/*
 * The search box of the company picker (customers/partials/company-picker).
 *
 * Deliberately not `data-ak-filters`: that one writes the terms into the
 * address bar, and this search happens in a modal over a customer — the
 * URL it would rewrite is the customer's. What is left is small enough to say
 * in one place: type, and the server redraws the options slot.
 *
 * The server, and not a filter over a list sent up front, because the same
 * comparison that decides what is listed is the one the attach resolves a typed
 * name with — see App\View\Components\Customers\CompanyOptions.
 */
const DEBOUNCE_MS = 220

export function init() {
    document.querySelectorAll('[data-ak-company-picker]').forEach((input) => {
        if (input.companyPickerEventAdded === true) return
        input.companyPickerEventAdded = true

        let timer = 0
        let latest = 0
        // What the options on screen were drawn for. Not the same thing as
        // what is in the box: between a keystroke and the request coming back,
        // the list is answering the previous question.
        let drawnFor = input.value

        const refresh = async () => {
            const term = input.value
            const request = ++latest

            try {
                const response = await ajaxModule.init(
                    'GET',
                    input.dataset.akCompanyPicker + '?search=' + encodeURIComponent(term),
                )
                const data = await response.json()

                // Answers can arrive out of order, and the list is what a click
                // then writes into the record — so anything but the newest
                // request is dropped rather than painted over the newer one.
                if (request !== latest) return

                updateSlots(data)
                drawnFor = term
            } catch (error) {
                // A search that fails leaves the list it had: a dialog over a
                // modal, for something the next keystroke retries, is worse
                // than the stale row the person can see.
                console.error('Company search failed:', error)
            }
        }

        input.addEventListener('input', () => {
            clearTimeout(timer)
            timer = setTimeout(refresh, DEBOUNCE_MS)
        })

        input.addEventListener('keydown', async (event) => {
            if (event.key === 'Enter') {
                event.preventDefault()
                clearTimeout(timer)

                // Enter takes the top of the list — an existing company while
                // one matches, the offer to create once none does. Which means
                // the list has to be the list for what is *in the box*: typing
                // a name and pressing Enter inside the debounce would otherwise
                // attach whatever the previous search had put in first place.
                if (input.value !== drawnFor) await refresh()

                options()[0]?.click()

                return
            }

            if (event.key === 'ArrowDown') {
                event.preventDefault()
                options()[0]?.focus()
            }
        })

        // The modal has just been injected and nothing in it is focused yet.
        input.focus()
    })
}

function options() {
    return Array.from(document.querySelectorAll('[data-ak-company-option]'))
}

// Arrow keys inside the list, registered once at module load rather than per
// row: the rows are replaced on every search, and a listener attached to each
// would be re-attached to their replacements for as long as the modal is open.
document.addEventListener('keydown', (event) => {
    const option = event.target.closest?.('[data-ak-company-option]')
    if (!option) return

    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return

    event.preventDefault()

    const all = options()
    const next = all.indexOf(option) + (event.key === 'ArrowDown' ? 1 : -1)

    if (next < 0) {
        document.querySelector('[data-ak-company-picker]')?.focus()

        return
    }

    all[next]?.focus()
})
