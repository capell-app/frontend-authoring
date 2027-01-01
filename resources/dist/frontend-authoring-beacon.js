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

    function previewBar() {
        return document.querySelector('[data-workspace-preview]')
    }

    // The bar of a workspace preview sits in the same corner: stay above it.
    function placeEditButton() {
        const link = document.getElementById('capell-edit-page-button')

        if (!link) {
            return
        }

        const bar = previewBar()
        const space = bar ? bar.offsetHeight + 8 : 0

        link.style.bottom = `calc(max(1rem, env(safe-area-inset-bottom)) + ${space}px)`
    }

    function showEditButton(edit) {
        if (
            !edit ||
            typeof edit.url !== 'string' ||
            edit.url === '' ||
            typeof edit.label !== 'string'
        ) {
            return
        }

        let link = document.getElementById('capell-edit-page-button')

        if (!link) {
            link = document.createElement('a')
            link.id = 'capell-edit-page-button'
            link.style.cssText = [
                'position:fixed',
                'right:max(1rem, env(safe-area-inset-right))',
                'bottom:max(1rem, env(safe-area-inset-bottom))',
                'z-index:2147483000',
                'padding:0.5rem 0.875rem',
                'border-radius:999px',
                'background:#111827',
                'color:#fff',
                'font:500 0.875rem/1.25 system-ui, sans-serif',
                'text-decoration:none',
                'box-shadow:0 4px 12px rgba(0, 0, 0, 0.2)',
            ].join(';')

            const bar = previewBar()

            // The button is above the bar, so the Tab key reaches it first.
            if (bar) {
                bar.before(link)
            } else {
                document.body.appendChild(link)
            }
        }

        placeEditButton()
        link.href = edit.url
        link.textContent = edit.label
    }

    function removeEditButton() {
        document.getElementById('capell-edit-page-button')?.remove()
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

                if (!response.ok) {
                    // A server fault says nothing about the person: ask again on the next page.
                    removeEditButton()

                    return null
                }

                return response.json()
            })
            .then((payload) => {
                // Only "not staff" stops the beacon for this tab. Staff keep asking on later
                // pages, because their right to edit can differ from page to page.
                if (!payload) {
                    return
                }

                if (payload.staff !== true) {
                    setSessionBackoff()

                    return
                }

                if (payload.edit) {
                    showEditButton(payload.edit)
                } else {
                    removeEditButton()
                }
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

    // A narrower window can give the bar a second line.
    window.addEventListener('resize', placeEditButton)
    document.addEventListener('livewire:navigated', queueBeacon)
    document.addEventListener('inertia:navigate', queueBeacon)
})()
