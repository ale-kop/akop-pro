/*------------------------------------------------
    Step progress — a small motion when a step changes state

    The WhatsApp setup card is a slot, re-rendered whole: by the pairing poll
    every three seconds, by the history choice, and by the reload that ends
    Meta's popup. Animating whatever was just rendered would replay every
    motion on every poll tick, and the one change that matters would look like
    all the others.

    So the server names each part that can change state with
    `data-ak-step-key` — what it says, not where it is ("step1:done",
    "bar1:on") — and this module marks `data-entered="true"` only on the keys
    that were not on screen the last time this card was seen. The CSS does the
    rest (`motion-safe:data-[entered=true]:animate-step-*`), so the motion lives
    in the Blade next to the element it moves.

    "Last time" is kept in sessionStorage as well as in memory: the connection
    ends in a full reload (`reload: 1`), and the step that just finished is
    exactly the one worth showing. The first sight of the card in a session
    animates nothing — there is no "before" to progress from. Storage can be
    missing or refuse (private windows), and then memory alone still covers
    every update that does not reload.
-------------------------------------------------*/

const handled = new WeakSet()
const memory = new Map()

const recall = (key) => {
    if (memory.has(key)) return memory.get(key)

    try {
        const stored = sessionStorage.getItem(key)

        return stored === null ? null : JSON.parse(stored)
    } catch {
        return null
    }
}

const remember = (key, keys) => {
    memory.set(key, keys)

    try {
        sessionStorage.setItem(key, JSON.stringify(keys))
    } catch {
        // Memory still has it; only a reload forgets.
    }
}

export function init() {
    document.querySelectorAll('[data-ak-step-progress]').forEach((root) => {
        // Every slot update re-runs every module's init(), including updates
        // to other slots on the page: a card already compared stays as it is.
        if (handled.has(root)) return
        handled.add(root)

        const storageKey = 'ak-step-progress:' + root.dataset.akStepProgress
        const parts = [...root.querySelectorAll('[data-ak-step-key]')]
        const before = recall(storageKey)

        if (Array.isArray(before)) {
            const known = new Set(before)

            parts.forEach((part) => {
                if (!known.has(part.dataset.akStepKey)) part.dataset.entered = 'true'
            })
        }

        remember(storageKey, parts.map((part) => part.dataset.akStepKey))
    })
}
