import {getURLWithoutSearchParams} from "./search-params"
import {updateSlots} from "./ajax-slot"
import * as ajaxModule from './ajax'
import {showWarning} from "./ajax-post"

// Filter forms have no method/action — they rely entirely on JS (keypress/change
// listeners below). Without this, pressing Enter in a filter field can trigger a
// native form submit (GET to the current URL), bypassing the AJAX flow entirely.
// Registered at module load, not inside init(), to avoid listener accumulation
// when initAllModules() re-runs after slot updates.
document.addEventListener('submit', (e) => {
    if (e.target.querySelector('[data-ak-filters]')) {
        e.preventDefault()
    }
})

export function init() {
    let filterTriggers = document.querySelectorAll('[data-ak-filters]')
    if (filterTriggers[0]) {
        filterTriggers.forEach((trigger) => {

            let data = trigger.dataset.akFilters ? JSON.parse(trigger.dataset.akFilters) : {}

            if (data.clearFilters === true) {
                if (trigger.clearFiltersEventAdded !== true) {
                    trigger.addEventListener(data.event || 'click', (event) => {
                            clearFiltersAndSubmit()
                    }, {once: true})
                    trigger.clearFiltersEventAdded = true
                    return
                }
            }

            if (data.clearOneFilter === true) {
                if (trigger.clearOneFilterEventAdded !== true) {
                    trigger.addEventListener(data.event || 'click', (event) => {
                        clearOneFilter(data.filterName)
                    }, {once: true})
                    trigger.clearOneFilterEventAdded = true
                    return
                }
            }

            // Writes a value into the filter form and submits it — what the
            // calendar's ‹ › arrows are: the week they move to is decided on
            // the server and rendered into the button, so the browser only has
            // to put it in the form. Deliberately not `once`: an arrow is
            // clicked repeatedly by design, unlike the clear-filter triggers
            // above, which are replaced by the slot they re-render.
            if (data.setFilters) {
                if (trigger.setFiltersEventAdded !== true) {
                    trigger.addEventListener(data.event || 'click', (event) => {
                        let form = document.getElementById(data.formId)
                        if (!form) return

                        Object.entries(data.setFilters).forEach(([name, value]) => {
                            let field = form.querySelector('[name="' + name + '"]')
                            if (field) field.value = value
                        })

                        executeFilters(data.formId, data.url, event)
                    })
                    trigger.setFiltersEventAdded = true
                }
                return
            }

            if (!data.formId) {
                return false
            }

            let options = {
                once: data.once || false,
            }

            // `reset` names fields a change here invalidates — what a timeline's
            // "Ver mais" opened belongs to the search it was opened under, so a
            // new search starts again from the first page.
            const apply = (event) => {
                let form = document.getElementById(data.formId)
                ;(data.reset || []).forEach((name) => {
                    let field = form?.querySelector('[name="' + name + '"]')
                    if (field) field.value = ''
                })

                executeFilters(data.formId, data.url, event)
            }

            if (trigger.filtersEventAdded !== true) {

                trigger.addEventListener(data.event || 'click', (event) => {

                    if (data.event === 'keypress' || data.event === 'keyup') {
                        let key = event.key
                        if (key === 13 || key === 'Enter') {
                            apply(event)
                        }
                    } else {
                        apply(event)
                    }

                }, options)
                trigger.filtersEventAdded = true
            }
        })
    }
}

export function executeFilters(formId, url, e) {

    let form = document.getElementById(formId) || false

    if (form) {

        let formData         = new FormData(form)
        let filteredFormData = new FormData()

        for (let [key, value] of formData.entries()) {
            if (key.startsWith('filter')) {
                filteredFormData.append(key, value)
            }
        }

        if (!filteredFormData.entries().next().done) {

            let browserSearchParams = new URLSearchParams(location.search)
            browserSearchParams     = clearFiltersAndReturn(browserSearchParams)

            let filterQuery = new URLSearchParams(filteredFormData)

            for (let [key, value] of filterQuery.entries()) {
                browserSearchParams.append(key, value)
            }

            // Inside the side panel the address bar belongs to the page under
            // it: a customer's timeline searched in the panel, over the
            // agenda, would otherwise leave the agenda's URL carrying the
            // timeline's terms — and the next reload applying them to it.
            if (!e?.target?.closest?.('#side-panel')) {
                let newUrl = getURLWithoutSearchParams() + '?' + browserSearchParams.toString()
                history.replaceState(null, null, newUrl)
            }
            applyFilters(browserSearchParams, url)
            e.stopPropagation()
        }
    }
}

export function clearOneFilterAndReturn(searchParamsObject, filterName) {
    for (let [key, value] of searchParamsObject.entries()) {
        if (key === filterName) {
            searchParamsObject.delete(key)
        }
    }
    return searchParamsObject
}

export function clearFiltersAndReturn(searchParamsObject) {
    let newSearchParamsObject = new URLSearchParams()
    for (let [key, value] of searchParamsObject.entries()) {

        if (!key.startsWith('filter')) {
            newSearchParamsObject.append(key, value)
        }

        if (key.startsWith('page')){
            newSearchParamsObject.delete('page')
        }

    }
    return newSearchParamsObject
}

export function clearFiltersAndSubmit() {
    let filterQuery = new URLSearchParams(location.search)

    filterQuery = clearFiltersAndReturn(filterQuery)

    window.location.search = filterQuery
}

export function clearOneFilter(filterName) {
    let filterQuery = new URLSearchParams(location.search)

    filterQuery = clearOneFilterAndReturn(filterQuery, filterName)

    window.location.search = filterQuery
}

// Only the latest request may redraw the list. Two clicks on the calendar's
// "next week" send two requests, and the answers can come back in either
// order: without this the board could end up a week behind the address bar,
// which `history.replaceState()` has already moved on.
let latest = 0

export async function applyFilters(formData, url) {
    let searchParams = new URLSearchParams(formData)
    const request = ++latest

    try {
        const response = await ajaxModule.init('GET', url + '?' + searchParams)
        const data = await response.json()

        if (request !== latest) return

        updateSlots(data)
    } catch (error) {
        if (request !== latest) return

        // Same channel every other failure in the app uses — a raw alert() is
        // both untranslated and outside the toast system.
        showWarning({
            message: error.response && error.response.status === 422
                ? 'Erro de validação. Confira os filtros e tente de novo.'
                : 'Não foi possível aplicar os filtros. Tente de novo.',
        })
    }
}
