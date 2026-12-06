/*------------------------------------------------
    Meta's Embedded Signup

    The popup is hosted by Meta and talks to us through two independent
    channels, which have to be correlated:

    1. postMessage — the session events (FINISH, CANCEL, ERROR and, in
       Coexistence, FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING). This is the
       "session logging" Meta requires from anyone onboarding WhatsApp Business
       app users; without it App Review rejects the app.
    2. the FB.login callback — the `code` that becomes the customer's token.

    The two arrive in no guaranteed order, and neither is enough on its own: the
    event says what happened, the code is what allows acting. That is why the
    session is kept here until the code arrives, and only then is the server
    called to finish.

    Recording the session does not depend on the code: a CANCEL never produces
    one and still has to be stored — it is what support reads later to know which
    screen the customer gave up on.
-------------------------------------------------*/

import * as ajax from './ajax'
import { updateSlots } from './ajax-slot'

const SDK_SRC = 'https://connect.facebook.net/en_US/sdk.js'

let config = null
let sdk = null
let lastSession = null

/*  Whether Meta's popup is open, for the flow behind it: the root carries it as
    `data-signup-open`, and the screen swaps to "Termine na janela da Meta" with
    `group-data-[signup-open=true]` — no markup is built here. Kept in the module
    as well, because a slot re-render (the history refreshed on returning to the
    tab, say) replaces the root while the popup is still up.  */
let signupOpen = false

const markOpen = (open) => {
    signupOpen = open

    const root = document.querySelector('[data-ak-wa-signup]')
    if (root) root.dataset.signupOpen = String(open)
}

/*  Set once the SDK has finished initializing. Deliberately a flag and not the
    FB object itself: while sdk.js is still loading, `window.FB` is a *stub* that
    queues calls (recognizable by its `__buffer`) instead of performing them.
    Caching that stub means every later FB.login() gets silently buffered —
    it returns normally, throws nothing, and opens no popup. Read `window.FB`
    fresh at call time so the real SDK is always the one being called.  */
let sdkReady = false

const post = (url, data) => {
    const body = new FormData()
    Object.entries(data).forEach(([key, value]) => {
        body.append(key, typeof value === 'object' ? JSON.stringify(value) : value)
    })

    return ajax.init('POST', url, body)
}

/*  The real SDK is present, as opposed to the stub that only queues calls.

    `sdk.js` is a loader: it fetches the actual bundle
    (connect.facebook.net/en_US/bundle/sdk.js) asynchronously and, until that
    lands, `window.FB` is a placeholder carrying `__buffer`. Calling login() on
    it buffers the call — returns normally, throws nothing, opens no popup. This
    cost hours to find precisely because every symptom looks like a blocked
    popup.  */
const sdkLoaded = () => Boolean(window.FB) && ! window.FB.__buffer

/*  Loads the SDK exactly once. The promise is cached: two quick clicks must not
    initialize FB twice.  */
const loadSdk = () => {
    if (sdk) return sdk

    sdk = new Promise((resolve, reject) => {
        const ready = () => {
            window.FB.init({
                appId: config.appId,
                autoLogAppEvents: true,
                xfbml: true,
                version: config.graphVersion,
            })
            sdkReady = true
            resolve(window.FB)
        }

        if (sdkLoaded()) return ready()

        /*  What the SDK itself calls once the bundle is genuinely ready — the
            script's own `onload` only reports the loader, which is the trap
            described above. Assigned before the tag is appended so it cannot be
            missed.  */
        window.fbAsyncInit = ready

        const existing = document.querySelector(`script[src="${SDK_SRC}"]`)

        if (existing) return

        const script = document.createElement('script')
        script.async = true
        script.crossOrigin = 'anonymous'
        script.src = SDK_SRC
        script.onerror = () => reject(new Error('Não foi possível carregar o SDK da Meta.'))
        document.head.appendChild(script)
    })

    return sdk
}

/*  Channel 1 — the session events.

    The listener sits at module level, outside init(): initAllModules() runs
    again on every slot update, and one listener per call would duplicate every
    recorded event.  */
/*  `endsWith('facebook.com')` would match `https://evil-facebook.com`, which
    anyone can own: opening the app with window.open would be enough to forge a
    session event and pollute precisely the record App Review reads. The dot
    before the domain is what separates a subdomain from a suffix.  */
const fromMeta = (origin) => {
    try {
        const { protocol, hostname } = new URL(origin)

        return protocol === 'https:' && (hostname === 'facebook.com' || hostname.endsWith('.facebook.com'))
    } catch {
        // origin opaca ("null"), de sandbox ou data: URI.
        return false
    }
}

window.addEventListener('message', (e) => {
    if (!fromMeta(e.origin)) return

    // The docs show `e.data` as a JSON string, but the popup also sends an
    // already-deserialized object depending on the flow's version. JSON.parse of
    // an object throws, and the catch would swallow exactly the event that
    // matters.
    let payload = e.data

    if (typeof payload === 'string') {
        try {
            payload = JSON.parse(payload)
        } catch {
            // The popup emits messages that are not JSON. Not our error.
            return
        }
    }

    if (typeof payload !== 'object' || payload === null) return

    if (payload.type !== 'WA_EMBEDDED_SIGNUP' || !config) return

    lastSession = payload

    // Recording must not depend on the code: a CANCEL will never have one.
    post(config.sessionUrl, { payload }).catch(() => {
        window.Toast?.show('Não foi possível registrar esta etapa do cadastro.', 'warning')
    })
})

/*  The popup closed with no code, and three different stories end here. The
    difference matters to the person looking at the screen, because until now all
    three looked identical: the window vanished and nothing on the page changed.

    The third one is the reason this exists. Meta renders some failures *inside*
    its own window — an invalid business id, for instance — and emits no
    postMessage at all. Nobody finds out: not the person, who is left with an
    error code that is not in the documentation, and not support, who has no row
    to read. So that case is recorded here, from our side, clearly marked as
    ours.  */
const reportUnfinished = () => {
    markOpen(false)

    const event = lastSession?.event ?? null

    if (event === 'ERROR') {
        const data = lastSession?.data ?? {}

        window.Toast?.open({
            title: 'WhatsApp',
            type: 'error',
            // Meta's own text: it is the only one that knows what happened, and
            // rewriting it would cost support the error code.
            content:
                data.error_message ||
                'A Meta recusou o cadastro. Tente novamente ou fale com o suporte.',
        })

        return
    }

    if (event === 'CANCEL') {
        window.Toast?.show(
            'Cadastro interrompido antes de concluir. Nada foi alterado — dá para recomeçar quando quiser.',
            'warning',
        )

        return
    }

    window.Toast?.open({
        title: 'WhatsApp',
        type: 'warning',
        content:
            'A janela da Meta foi fechada sem concluir a conexão e sem informar o motivo. ' +
            'Se apareceu uma mensagem de erro dentro dela, ela vem da Meta — o suporte do ' +
            'AKOP Pro consegue investigar pelo registro desta tentativa.',
    })

    // What support reads later. `source` is what tells this row apart from
    // Meta's own events, which keep being recorded exactly as they arrive.
    post(config.sessionUrl, {
        payload: {
            type: 'WA_EMBEDDED_SIGNUP',
            event: 'CLOSED_WITHOUT_RESULT',
            source: 'akop-pro',
        },
    }).catch(() => {})
}

/*  Channel 2 — the code.  */
const onLogin = (response) => {
    const code = response?.authResponse?.code

    if (!code) {
        reportUnfinished()

        return
    }

    post(config.finishUrl, { code, session: lastSession ?? {} })
        .then((res) => res.json())
        .then((data) => {
            if (data.message) window.Toast?.show(data.message, data.type ?? 'success')
            if (data.reload) window.location.reload()
            else markOpen(false)
        })
        .catch(() => {
            markOpen(false)
            window.Toast?.show('O cadastro foi concluído na Meta, mas falhou ao salvar aqui.', 'error')
        })
}

const login = () =>
    window.FB.login(onLogin, {
        config_id: config.configId,
        response_type: 'code',
        // Without this the SDK returns a user token instead of the
        // code — and the customer's token only comes out of exchanging
        // the code on the server, where the app secret can live.
        override_default_response_type: true,
        extras: {
            setup: {},
            // What actually asks Meta for the Coexistence sub-flow. Without it
            // the popup runs the standard flow — the WABA step only offers
            // "create a WhatsApp Business account", never the option to connect
            // the number that already lives in the phone's app — and nothing
            // reports the difference. The config_id alone does not select it,
            // and this does not appear on the implementation page either, only
            // on "Onboard WhatsApp Business app users". The old value
            // `coexistence` was retired by Meta.
            featureType: 'whatsapp_business_app_onboarding',
            // This is the parameter that turns on the session
            // postMessages. Without it the signup works just the same and
            // emits no event at all — the popup opens, completes, and the
            // session logging stays empty with no error anywhere. A
            // string, not a number.
            sessionInfoVersion: '3',
        },
    })

const openSignup = () => {
    /*  Already initialized: call straight through. Keeping FB.login() inside
        the click's own tick is good practice for a popup, though it was not
        what broke this — the stub described above was. Deferring through a
        `.then()` here would only add a pointless microtask hop.  */
    if (sdkReady) return login()

    loadSdk()
        .then(login)
        .catch(() => {
            markOpen(false)
            window.Toast?.show('Não foi possível abrir o cadastro da Meta.', 'error')
        })
}

/*------------------------------------------------
    A decisão sobre o histórico é o portão do Conectar

    Importar as conversas que já existiam no celular é decisão de LGPD da
    organização, e a janela da Meta é de 24h a partir do onboarding — não dá
    para perguntar depois. Então o botão nasce desabilitado (pelo servidor, em
    `hasDecidedAboutHistoryImport`) e só abre quando a escolha volta gravada.

    Quem manda é sempre o servidor: o JS não habilita nada por conta própria,
    só reage ao 200. Sem decisão no banco não existe caminho até o FB.login.
-------------------------------------------------*/

const startButton = () => document.querySelector('[data-ak-wa-signup-start]')

/*  What describes the state is always the server: both the write and the
    re-read return the whole card rendered, and `updateSlots` swaps it in. The JS
    neither reassembles the sentence nor decides `disabled` on its own — and since
    the slot comes back from the database, a refused POST leaves the screen exactly
    as it was.  */
const applyCard = (data) => {
    updateSlots(data)

    /*  updateSlots has already called initAllModules(), which re-runs the
        init() below: config re-read from the new card and the SDK preloaded if
        the button arrived enabled.  */
}

document.addEventListener('change', (e) => {
    const choice = e.target.closest('[data-ak-wa-history-choices] input[name="import_whatsapp_history"]')
    if (!choice || !config) return

    const button = startButton()
    if (button) button.disabled = true

    /*  POST with `_method`, not a real PATCH: PHP only populates a multipart
        request body on POST, and a PATCH with FormData would reach Laravel with
        no fields at all.  */
    post(config.historyUrl, { _method: 'PATCH', import_whatsapp_history: choice.value })
        .then((res) => res.json())
        .then(applyCard)
        .catch(() => {
            refreshCard()
            window.Toast?.show('Não foi possível registrar a decisão sobre o histórico.', 'error')
        })
})

/*  The same decision is editable in /organization. With both screens open, this
    one would show the old choice — and it is while looking at it that the admin
    clicks Conectar. Bringing focus back to the tab restores the card from the
    database.

    GET only: whoever cannot view the organization never reaches this screen, and
    an error here must not become a toast on top of someone who asked for
    nothing.  */
const refreshCard = () => {
    if (!config?.historyStateUrl) return

    ajax.init('GET', config.historyStateUrl)
        .then((res) => res.json())
        .then(applyCard)
        .catch(() => {})
}

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') refreshCard()
})

document.addEventListener('click', (e) => {
    const trigger = e.target.closest('[data-ak-wa-signup-start]')
    if (!trigger || trigger.disabled || !config) return

    /*  An earlier attempt that failed on our server does not reload the page,
        so lastSession would survive. If this time's postMessage does not arrive,
        finish would receive the previous attempt's session — and that session is
        what decides isCoexistence() and the phone_number_id.  */
    lastSession = null

    markOpen(true)
    openSignup()
})

export function init() {
    const root = document.querySelector('[data-ak-wa-signup]')

    if (!root) return

    config = JSON.parse(root.dataset.akWaSignup)

    if (signupOpen) root.dataset.signupOpen = 'true'

    /*  A button that arrives enabled means the decision was made on another
        visit: no `change` passes through here to preload the SDK, and the click
        on Conectar would be the first to ask for it — waiting on the network with
        the user's gesture already spent, which is how the popup ends up blocked.
        The promise is cached, so calling it again later reloads nothing.  */
    if (startButton()?.disabled === false) loadSdk().catch(() => {})
}
