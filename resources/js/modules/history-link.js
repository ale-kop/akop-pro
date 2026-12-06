import * as ajaxModule from './ajax'
import {updateSlots} from './ajax-slot'

/*------------------------------------------------
    "Ver no histórico"

    A highlight or a recommendation names the message it came from. The link's
    address is the customer's, asking for the window around that message
    (`filter[around]`), which is what works from another screen, in a new tab
    or with no script at all.

    In the customer's panel, when the message is already drawn there is
    nothing to fetch: scroll to it and mark it. When it is not, the same
    address asked for as JSON answers with the timeline around it — what the
    timeline's own filters ask for — so the timeline is redrawn in place,
    instead of the whole screen being swapped for the customer's address and
    the panel losing what it was opened over.

    A delegated listener at module load, not in `init()`: the links live in
    slots that are replaced whole, and anything bound to the old node would go
    with it.
-------------------------------------------------*/

function mark(row) {
    document.querySelectorAll('[data-focus="true"]').forEach((marked) => {
        marked.dataset.focus = 'false'
    })
    row.dataset.focus = 'true'
    row.scrollIntoView({behavior: 'smooth', block: 'center'})
}

async function redrawAround(link) {
    const url = new URL(link.href, location.href)
    url.hash = ''

    try {
        const response = await ajaxModule.init('GET', url.toString())
        updateSlots(await response.json())
    } catch {
        // The address still works as a page.
        location.href = link.href
        return
    }

    const row = document.getElementById(link.dataset.akHistoryLink)
    if (row) mark(row)
}

document.addEventListener('click', (event) => {
    const link = event.target.closest('[data-ak-history-link]')
    if (!link) return

    // A new tab, a new window or a download is the person's choice of how to leave.
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return

    const row = document.getElementById(link.dataset.akHistoryLink)

    if (row) {
        event.preventDefault()
        mark(row)
        return
    }

    if (link.closest('#side-panel')) {
        event.preventDefault()
        redrawAround(link)
    }
})

export function init() {}
