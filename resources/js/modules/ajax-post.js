import * as ajaxModule from './ajax'
import {updateSlots} from './ajax-slot'
import SidePanel from './side-panel'
import {showInline} from './inline-message'
import {showLabel} from './message-label'

document.addEventListener('DOMContentLoaded', () => {
    document.body.addEventListener('click', function (e) {
        const ajaxElement = e.target.closest('[data-ak-ajax]')
        if (!ajaxElement) return

        e.preventDefault() // prevents native form submission on button click
        e.stopPropagation()
        postData(e, ajaxElement)
    })

    document.body.addEventListener('submit', function (e) {
        const form = e.target

        // The button does not always live inside the form: in side panels it
        // sits in the footer, outside it, and links up through the `form="id"`
        // attribute. Without this second lookup, Enter would hit the `return`
        // below *before* preventDefault and the browser would do the native
        // submission — a full-page POST to the current URL.
        const ajaxButton = form.querySelector('[data-ak-ajax]')
            || (form.id && document.querySelector(`[data-ak-ajax="${form.id}"]`))

        if (!ajaxButton) return

        e.preventDefault()
        postData(e, ajaxButton)
    })
})

export async function postData(e, ajaxElement) {
    const button   = ajaxElement
    const formId   = button.getAttribute('data-ak-ajax')
    const form     = document.getElementById(formId)
    const action   = button.getAttribute('data-ak-action')
    const formData = new FormData(form)

    try {
        setButtonLoadingState(button, true)
        const response = await ajaxModule.init('POST', action, formData)
        await handleAjaxResponse(response, button)
    } catch (error) {
        let data     = {message: 'Ocorreu um erro inesperado.', type: 'warning'}
        let errorBody = {}
        let status    = null

        if (error.response) {
            try {
                errorBody = await error.response.json()
            } catch (_) {
                errorBody = {}
            }

            status = error.response.status

            // The session is gone — a modal with a dead "OK" button teaches
            // nothing. Follow the server's `redirect` straight to the login
            // page instead of reporting the error in place.
            if (status === 401) {
                window.location.href = errorBody.redirect || '/login'
                return
            }

            const messages = {
                400: 'Requisição inválida.',
                403: 'Proibido. Você não possui acesso a este recurso.',
                404: 'Recurso não encontrado.',
                422: 'Erro de validação.',
                500: 'Erro interno no servidor.',
            }
            // `||` and not `??`: an empty string from the server would win
            // over the table and open the "Atenção" modal with no text in it.
            data.message = errorBody.message?.trim() || messages[status] || `Erro inesperado: ${status}`
        } else {
            console.error('Network error or unexpected issue:', error)
            data.message = 'Erro de rede/conexão. Verifique sua conexão.'
        }

        console.error('Error during fetch:', error)

        // The mirror of `ak:ajax-success` below: lets the control that fired
        // the request answer for its own failure. Cancelling the event
        // suppresses the modal — which is what x-forms.inline-edit does, since
        // a field showing the server's sentence under the value that was
        // refused does not also need a dialog in the middle of the screen.
        //
        // Cancelable and opt-in, so every caller that does not listen keeps the
        // modal it has always had.
        const handled = !button.dispatchEvent(new CustomEvent('ak:ajax-error', {
            bubbles: true,
            cancelable: true,
            detail: {...data, status},
        }))

        if (!handled) showWarning(data)
    } finally {
        setButtonLoadingState(button, false)
    }
}

async function handleAjaxResponse(response, button) {
    let data
    try {
        data = await response.json()
    } catch (error) {
        console.error('Error parsing JSON:', error)
        showWarning({message: 'Não foi possível ler a resposta do servidor.'})
        return
    }

    // A response carrying a redirect and nothing to say is navigation, not a
    // confirmation: go straight there rather than redraw slots on a page that
    // is about to be replaced.
    if (data.redirect && !data.message?.trim()) {
        window.location.replace(data.redirect)
        return
    }

    // An answer about one thing on screen (`messageLabel`, an agenda entry)
    // is said on that thing, once the slots that redraw it are back; the toast
    // only when it is not on the page. A page reload has nothing to say it on.
    const labelled = typeof data.messageLabel === 'string' && data.reload !== 1

    if (!labelled) showSuccessAlert(data)
    updateSlots(data)
    if (labelled && !showLabel(data)) showSuccessAlert(data)

    // Lets a specific control (e.g. x-forms.inline-edit's confirm button)
    // react to its own request succeeding, without a second AJAX call or a
    // full slot re-render.
    button.dispatchEvent(new CustomEvent('ak:ajax-success', {bubbles: true, detail: data}))

    if (data.redirect) {
        window.location.replace(data.redirect)
    }

    if (data.modalIdToClose) {
        Modal.close(data.modalIdToClose)
    }

    if (data.closeSidePanel) {
        SidePanel.close()
    }
}

function setButtonLoadingState(button, isLoading) {
    const spinnerEl = button.querySelector('[data-spinner]')
    const labelEl   = button.querySelector('[data-label]')

    if (isLoading) {
        if (spinnerEl) {
            spinnerEl.classList.remove('opacity-0')
            spinnerEl.classList.add('absolute')
        }
        if (labelEl) {
            labelEl.classList.remove('hidden', 'opacity-100')
            labelEl.classList.add('opacity-0')
        }
        button.setAttribute('disabled', 'disabled')
        button.classList.add('cursor-progress')
        button.classList.remove('active:shadow-inner')
    } else {
        if (spinnerEl) {
            spinnerEl.classList.add('opacity-0', 'absolute')
        }
        if (labelEl) {
            labelEl.classList.remove('opacity-0')
            labelEl.classList.add('opacity-100')
        }
        button.removeAttribute('disabled')
        button.classList.remove('cursor-progress')
        button.classList.add('active:shadow-inner')
    }
}

export function showValidationAlert(data) {
    Modal.loadAlert(data)
}

export function showWarning(data) {
    Modal.loadAlert({title: 'Atenção', content: data.message, type: 'warning'})
}

export function showSuccessAlert(data) {
    // No message means the response has nothing to say: the slot it redraws
    // is the answer (a pairing code appearing, a briefing starting).
    //
    // The title is the server's or nothing. It used to default to "Alerta",
    // which put that word in bold ahead of every confirmation ("Alerta
    // Alterações salvas.", in green) and, with no message, opened a strip
    // reading "Alerta" and nothing else. A controller that wants a title —
    // "Equipe", "WhatsApp" — sends one.
    if (!data.message?.trim()) {
        if (data.reload === 1) {
            if (data.goToURL) window.location.replace(data.goToURL)
            else window.location.reload()
        }
        return
    }

    if (data.reload === 1) {
        Modal.loadAlert({
            content: data.message,
            title  : data.title,
            type   : data.type || 'success',
            onClose: () => {
                if (data.goToURL) window.location.replace(data.goToURL)
                else window.location.reload()
            },
        })
        return
    }
    const params = {content: data.message, title: data.title, type: data.type || 'success'}
    if (showInline(params)) return
    Toast.open(params)
}
