export default window.Toast = {

    open(params) {
        if (params.content || params.title) {
            let container = document.getElementById('toast-container')

            let toastId = 'toast-' + Date.now()

            let toastTemplate = container.querySelector('#toast-template') // o componente Blade
            let newToast      = toastTemplate.cloneNode(true)

            // Update newly created element ID
            newToast.id = toastId
            newToast.classList.remove('hidden')

            // The tone comes off the template's own data attributes rather than
            // being built here: Tailwind only keeps a class it can see in a
            // scanned file, so a class name assembled in JS is purged from the
            // stylesheet and the bar renders colourless.
            let tone = toastTemplate.dataset['tone' + (params.type || 'info').replace(/^./, c => c.toUpperCase())]
                || toastTemplate.dataset.toneInfo

            newToast.classList.add(...tone.split(' '))

            setTimeout(() => {newToast.classList.remove('opacity-0', '-translate-y-2')},100)

            // textContent, never innerHTML: a toast's text is assembled from
            // user data on the server (`$member->name.' saiu da equipe.'`)
            // and arrives here as JSON, so parsing it as markup would make a
            // member's own name an injection point. Nothing in the app sends
            // HTML in a message — the validation renderer flattens to a plain
            // string — and the inline message bar already treats these same
            // params as text.
            newToast.querySelector('[data-slot="title"]').textContent   = params.title || ''
            newToast.querySelector('[data-slot="content"]').textContent = params.content || ''

            let possibleTypes = ['success', 'error', 'warning', 'info']

            possibleTypes.forEach(typeValue => {
                if (typeValue !== params.type) {
                    newToast.querySelector('[data-icon-' + typeValue + ']').classList.add('hidden')
                } else {
                    newToast.querySelector('[data-icon-' + typeValue + ']').classList.remove('hidden')
                }
            })

            container.prepend(newToast)

            newToast.querySelector('button').addEventListener('click', function () {
                Toast.close(newToast.id)
            })

            let timer = 100; // A quantidade de tempo (em percentual)
            let timerElement = newToast.querySelector('[data-timer]'); // O elemento da barra de tempo
            let interval = setInterval(() => {
                if (timer > 0) {
                    timer--;
                    timerElement.style.width = timer + '%';
                } else {
                    clearInterval(interval);
                    Toast.close(newToast.id)
                }
            }, 90);

            // Execute some code on close if needed
            if (params.onClose) {
                newToast.addEventListener('close', params.onClose)
            }
        }
    },

    // Convenience shorthand: Toast.show('Mensagem', 'success')
    show(message, type = 'success') {
        Toast.open({ content: message, type })
    },

    close(elementId) {
        const element = document.getElementById(elementId)

        if (!element) return;

        // Up and out, not down: it is docked under the navbar now, so sliding
        // it downwards would take it across the content it sits above.
        element.classList.add('-translate-y-2', 'opacity-0')

        setTimeout(() => {
            element.remove()
        }, 200)
    },

    // `Toast.loadAlert` used to live here as a byte-for-byte copy of
    // `Modal.loadAlert`, with no caller anywhere — it opened `#alert-modal`,
    // which is the modal's business and not the toast's. Removed rather than
    // fixed: keeping two copies of the same function means the next fix lands
    // in one of them.
}
