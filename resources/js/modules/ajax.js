export async function init(method, url, formData = null) {
    const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    const options = {
        method: method,
        headers: {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrfToken,
        },
    };

    if (formData) {
        options.body = formData;  // If we have form data, add it to the request body
    }

    const response = await fetch(url, options);

    if (!response.ok) {
        // If the response is not ok, throw an error with the response details
        const error = new Error(`HTTP error! Status: ${response.status}`);
        error.response = response; // Attach the response to the error
        throw error;
    }

    return response; // Return the full response to allow status checking in the caller
}

/*------------------------------------------------
    The HTML for #main-modal and #side-panel, which both ask for
    `{ "content": "<html>" }` and must fail the same way.

    They used to fail differently, and both badly. The modal said "Não
    encontrado" whatever had happened, a refused permission or a dead session
    included. The side panel never looked at the status at all, so it stayed
    open on its loading dots forever. Each also had its own copy of the fetch.
-------------------------------------------------*/
export async function loadContent(url) {
    const response = await init('GET', url)
    const data = await response.json()

    if (typeof data.content !== 'string') throw new Error('No content in the response')

    return data.content
}

// What the person is told when `loadContent()` fails: the server's own
// sentence when it sent one (they are pt-BR, see bootstrap/app.php), and the
// login page when the session is gone, which is what ajax-post.js does too.
export async function reportLoadFailure(error) {
    let message = 'Não foi possível abrir. Tente de novo.'

    if (error.response) {
        let body = {}
        try { body = await error.response.json() } catch { /* not JSON */ }

        if (error.response.status === 401) {
            window.location.href = body.redirect || '/login'
            return
        }

        message = body.message?.trim() || message
    }

    window.Modal?.loadAlert({ title: 'Atenção', content: message, type: 'warning' })
}
