/*  Only for `/components`: the loading-state demo, which shows a button's
    spinner for a second and a half. An entry of its own because the content
    security policy runs no inline script, and nobody else needs it.  */
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-ak-demo-spin]')
    if (!btn) return

    const label = btn.querySelector('[data-label]')
    const spinner = btn.querySelector('[data-spinner]')

    btn.disabled = true
    label.classList.add('opacity-0')
    spinner.classList.remove('opacity-0')

    setTimeout(() => {
        btn.disabled = false
        label.classList.remove('opacity-0')
        spinner.classList.add('opacity-0')
    }, 1500)
})
