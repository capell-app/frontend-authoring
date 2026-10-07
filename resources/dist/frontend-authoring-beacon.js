;(function () {
    const script = document.currentScript
    const endpointAttribute = script?.dataset.endpoint
    const SESSION_BACKOFF_KEY = 'capell_frontend_authoring_beacon_backoff'
    let lastRequestedUrl = null
    let sessionBackoff = false

    function hasAuthoringMarker() {
        return document.cookie
            .split(';')
            .some((cookie) => cookie.trim() === 'capell_authoring=1')
    }

    function hasSessionBackoff() {
        if (sessionBackoff) {
            return true
        }

        try {
            sessionBackoff =
                window.sessionStorage?.getItem(SESSION_BACKOFF_KEY) === '1'
        } catch {}

        return sessionBackoff
    }

    function setSessionBackoff() {
        sessionBackoff = true

        try {
            window.sessionStorage?.setItem(SESSION_BACKOFF_KEY, '1')
        } catch {}
    }

    function resolveEndpoint() {
        if (!endpointAttribute || !window.location.origin) {
            return null
        }

        try {
            const endpoint = new URL(endpointAttribute, window.location.origin)

            return endpoint.origin === window.location.origin ? endpoint : null
        } catch {
            return null
        }
    }

    function executeBootstrapScripts(scripts) {
        if (!Array.isArray(scripts)) {
            return
        }

        const nonce = document.querySelector('script[nonce]')?.nonce

        scripts.forEach((scriptContent) => {
            if (
                typeof scriptContent !== 'string' ||
                scriptContent.trim() === ''
            ) {
                return
            }

            const bootstrap = document.createElement('script')

            if (nonce) {
                bootstrap.nonce = nonce
            }

            bootstrap.text = scriptContent
            document.body.appendChild(bootstrap)
            bootstrap.remove()
        })
    }

    function requestBeacon() {
        if (hasSessionBackoff() || !hasAuthoringMarker()) {
            return
        }

        const endpoint = resolveEndpoint()

        if (!endpoint) {
            return
        }

        const currentUrl = window.location.href

        if (currentUrl === lastRequestedUrl) {
            return
        }

        lastRequestedUrl = currentUrl

        const csrfToken = document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute('content')
        const headers = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
        }

        if (csrfToken) {
            headers['X-CSRF-TOKEN'] = csrfToken
        }

        fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'error',
            headers,
            body: JSON.stringify({ url: currentUrl }),
        })
            .then((response) => {
                let responseOrigin

                try {
                    responseOrigin = new URL(response.url).origin
                } catch {
                    responseOrigin = null
                }

                if (
                    response.status === 401 ||
                    response.status === 403 ||
                    responseOrigin !== window.location.origin
                ) {
                    setSessionBackoff()

                    return null
                }

                return response.ok ? response.json() : null
            })
            .then((payload) => {
                if (
                    !payload ||
                    !Array.isArray(payload.scripts) ||
                    payload.scripts.length === 0
                ) {
                    setSessionBackoff()

                    return
                }

                executeBootstrapScripts(payload.scripts)
            })
            .catch(() => setSessionBackoff())
    }

    function queueBeacon() {
        if ('requestIdleCallback' in window) {
            window.requestIdleCallback(requestBeacon, { timeout: 2000 })

            return
        }

        window.setTimeout(requestBeacon, 1)
    }

    if (document.readyState === 'complete') {
        queueBeacon()
    } else {
        window.addEventListener('load', queueBeacon, { once: true })
    }

    document.addEventListener('livewire:navigated', queueBeacon)
    document.addEventListener('inertia:navigate', queueBeacon)
})()
