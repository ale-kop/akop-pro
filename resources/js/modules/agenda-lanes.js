/*------------------------------------------------
    The colour of each column of the agenda board

    A column (`x-agenda.lane`, `[data-ak-lane="mon"]`) wears its colour as
    `data-lane="violet"`; every colour is already a variant on it, so a pick is
    that one attribute. The choice is the browser's, kept in `localStorage` the
    way the page's background is (header.js, `akop.wash`): one object, column
    → colour, under `akop.agenda-lanes`.

    The server draws each column in its default (`data-lane-default`). `init()`
    puts the stored choices back — on load and after every redraw of the board
    (a week navigated to), which runs it again before anything is painted.

    A stored colour the column no longer offers (a swatch that went away) is
    ignored rather than trusted: the swatches in the column's own menu are the
    list of what it may be. Storage that refuses (a private window, blocked
    site data) leaves the defaults and the picks for this page only.
-------------------------------------------------*/

export const STORAGE_KEY = 'akop.agenda-lanes'

function stored() {
    try {
        const value = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}')

        return value && typeof value === 'object' && !Array.isArray(value) ? value : {}
    } catch {
        return {}
    }
}

function store(column, color) {
    const choices = stored()

    if (color === null) delete choices[column]
    else choices[column] = color

    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(choices))
    } catch {
        // Kept for this page only.
    }
}

const offers = (lane, color) => typeof color === 'string'
    && [...lane.querySelectorAll('[data-ak-lane-color]')].some((swatch) => swatch.dataset.akLaneColor === color)

function paint(lane, color) {
    lane.dataset.lane = color
    lane.querySelectorAll('[data-ak-lane-color]').forEach((swatch) => {
        swatch.dataset.selected = swatch.dataset.akLaneColor === color ? 'true' : 'false'
    })
}

document.addEventListener('click', (event) => {
    const swatch = event.target.closest('[data-ak-lane-color]')
    const reset = event.target.closest('[data-ak-lane-reset]')
    const lane = (swatch ?? reset)?.closest('[data-ak-lane]')
    if (!lane) return

    if (swatch) {
        paint(lane, swatch.dataset.akLaneColor)
        store(lane.dataset.akLane, swatch.dataset.akLaneColor)

        return
    }

    paint(lane, lane.dataset.laneDefault)
    store(lane.dataset.akLane, null)
})

export function init() {
    const choices = stored()

    document.querySelectorAll('[data-ak-lane]').forEach((lane) => {
        const color = choices[lane.dataset.akLane]

        paint(lane, offers(lane, color) ? color : lane.dataset.laneDefault)
    })
}
