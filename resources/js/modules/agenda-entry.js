/*------------------------------------------------
    An agenda entry being finished or edited

    The box answers the tap at once: the entry's `data-done` flips before the
    request goes out, so the check lands under the finger instead of a beat
    later. The answer then comes back as the list (and the modal) redrawn —
    new elements, which would otherwise arrive already in their final state
    with nothing to show that anything happened.

    So what was just done is remembered for a moment, by entry id, and the
    entries that come back carrying it are marked `data-just="done"` (or
    `"edited"`) once: the Blade turns that into the check popping and the
    card's brief flash (`motion-safe:data-[just=…]`). The same mechanism as
    `step-progress.js`: the server never knows, and a reload animates nothing.

    Finishing a task also throws a little confetti from where it was pressed
    (`celebrate.js`); reopening one does not.

    Delegated at module level, because every list of entries is a slot that is
    replaced whole; `init()` runs after each replacement and is where the
    marks are put on.

    **The listener captures.** The box and the "Concluir" carry `data-ak-ajax`,
    and `ajax-post.js` stops the click's propagation at `<body>` — so a
    listener on `document` in the bubbling phase never heard a single press,
    and none of this ran in the app while every test of it passed.
-------------------------------------------------*/

import {celebrateAt} from './celebrate'

const RECENT_MS = 4000

/** entry id → {state: 'done' | 'undone' | 'edited', at} */
const recent = new Map()

// Ids are numbers; anything else names no entry (and needs no escaping).
const entries = (id) => /^\d+$/.test(String(id)) ? document.querySelectorAll(`[data-entry-id="${id}"]`) : []

document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-ak-entry-toggle]')

    if (toggle) {
        const id = toggle.dataset.akEntryToggle
        const holder = toggle.closest('[data-entry-id]') ?? entries(id)[0]
        const done = holder?.dataset.done !== 'true'

        entries(id).forEach((entry) => {
            entry.dataset.done = done ? 'true' : 'false'
        })
        recent.set(id, {state: done ? 'done' : 'undone', at: Date.now()})

        if (done) celebrateAt(event, toggle)

        return
    }

    // Only the press that saves: on a field edited in place
    // (`x-forms.inline-edit`) that is its hidden submit, not the click that
    // opened the field.
    const edited = event.target.closest('[data-ak-ajax]')?.closest('[data-ak-entry-edited]')

    if (edited) {
        recent.set(edited.dataset.akEntryEdited, {state: 'edited', at: Date.now()})
    }
}, true)

export function init() {
    const now = Date.now()

    recent.forEach(({state, at}, id) => {
        if (now - at > RECENT_MS) {
            recent.delete(id)

            return
        }

        const found = entries(id)

        if (found.length === 0) return

        found.forEach((entry) => {
            // Re-set so the animation plays again on an element that kept it.
            delete entry.dataset.just
            void entry.offsetWidth
            entry.dataset.just = state
        })
        recent.delete(id)
    })
}
