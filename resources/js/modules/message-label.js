/*------------------------------------------------
    The answer said on the thing it is about

    A response that names a label (`messageLabel`, e.g. "entry-12") has its
    `message` shown on every `[data-ak-message-label="entry-12"]` on the page —
    a small pill on the entry, in the toast's tone, that fades on its own —
    instead of in the toast. The toast is in the page's flow at the top: it
    pushes everything under it down, far from where the person was looking.

    Called by `ajax-post.js` after the slots are back, since the slots are what
    carry the labels (`x-agenda.message-label`). Answers `false` when the page
    has no such label, and the caller falls back to the toast: an answer is
    never lost because the screen did not have a place for it.

    The tones are the toast's, read off its template (`toneClasses()`), for the
    reason frontend.md gives: a class name built here would be purged.
-------------------------------------------------*/

import {toneClasses} from './inline-message'

export const SHOWN_MS = 2600
export const FADE_MS = 500

/** label → {leave, hide, tone}: a second answer restarts the first's clock. */
const state = new WeakMap()

export function showLabel(data) {
    const text = (data?.message || data?.title || '').trim()

    // Nothing to say is said nowhere — the toast would not open either.
    if (!text) return true

    const key = data?.messageLabel
    if (typeof key !== 'string' || !/^[\w-]+$/.test(key)) return false

    const labels = document.querySelectorAll(`[data-ak-message-label="${key}"]`)
    if (labels.length === 0) return false

    const tone = toneClasses(data.type)
    labels.forEach((label) => say(label, text, tone))

    return true
}

function say(label, text, tone) {
    const previous = state.get(label)

    if (previous) {
        clearTimeout(previous.leave)
        clearTimeout(previous.hide)
        label.classList.remove(...previous.tone)
    }

    label.textContent = text
    label.classList.add(...tone)
    delete label.dataset.leaving
    label.dataset.shown = 'true'

    state.set(label, {
        tone,
        leave: setTimeout(() => {
            label.dataset.leaving = 'true'
        }, SHOWN_MS),
        hide: setTimeout(() => {
            delete label.dataset.shown
            delete label.dataset.leaving
            label.textContent = ''
            state.delete(label)
        }, SHOWN_MS + FADE_MS),
    })
}
