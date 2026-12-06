/*------------------------------------------------
    Show or hide a block on click — "Alterar senha" opening the password
    fields, "Alterar" opening the history decision again.

    `data-ak-toggle` names the element by id — or several, space-separated,
    to swap a view for its edit form; `data-ak-toggle-classes` lists the
    classes to flip on each (`hidden`, or `hidden flex` for a flex element,
    which a lone `hidden` would bring back as a block).

    It used to also toggle on hover, on mouseout, once only, on an outside
    click and after a delay, none of which anything used. The hover mode cost
    a capturing `mouseenter` listener that ran on every element the pointer
    crossed, on every page. A menu that closes on an outside click is
    x-forms.dropdown, not this.

    Pure event delegation — registered once at module load, works with
    dynamic content.
-------------------------------------------------*/

document.addEventListener('click', (e) => {
    if (!(e.target instanceof Element)) return

    const trigger = e.target.closest('[data-ak-toggle]')
    if (!trigger) return

    const classes = (trigger.dataset.akToggleClasses || '').split(' ').filter(Boolean)

    trigger.dataset.akToggle.split(' ').filter(Boolean)
        .map((id) => document.getElementById(id))
        .filter(Boolean)
        .forEach((element) => classes.forEach((toggleClass) => element.classList.toggle(toggleClass)))
})

// No-op — delegation is registered at module load above.
// Kept so initAllModules() can call it safely after slot updates.
export function init() {}
