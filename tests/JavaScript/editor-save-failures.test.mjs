import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = readFileSync(
    new URL(
        '../../resources/views/editor/save-failures.blade.php',
        import.meta.url,
    ),
    'utf8',
)
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/<\/?script>/g, '')

const COMPONENT = 'capell-frontend-authoring.edit-region-field'

const messages = {
    session_expired: 'Session expired.',
    server_error: 'Server error.',
    unreachable: 'Unreachable.',
    forbidden: 'Forbidden.',
    rejected: 'Rejected.',
    needs_page_editor: 'Needs page editor.',
}

// Builds a page with a notice element and a Livewire 4 style interceptMessage. Each message gets the
// callbacks Livewire hands out: onSuccess, onFailure ({ error }, a network failure) and onError
// ({ response, body, preventDefault }, an HTTP error response).
function setup() {
    const alert = {
        hidden: true,
        textContent: '',
        dataset: { messages: JSON.stringify(messages) },
        removeAttribute(name) {
            if (name === 'hidden') this.hidden = false
        },
        setAttribute(name) {
            if (name === 'hidden') this.hidden = true
        },
    }
    const listeners = {}
    const document = {
        querySelector: (selector) =>
            selector === '[data-capell-authoring-save-failure]' ? alert : null,
        addEventListener: (name, callback) => {
            listeners[name] = callback
        },
    }
    const interceptors = []
    const Livewire = {
        interceptMessage: (callback) => interceptors.push(callback),
    }

    new Function('document', 'window', source)(document, { Livewire })

    // Livewire starts after the shell scripts run, so the interceptor installs on livewire:init.
    listeners['livewire:init']?.()

    function send(name) {
        const handlers = {}
        let prevented = false

        interceptors.forEach((interceptor) =>
            interceptor({
                message: { component: { name } },
                onSuccess: (cb) => (handlers.success = cb),
                onFailure: (cb) => (handlers.failure = cb),
                onError: (cb) => (handlers.error = cb),
            }),
        )

        return {
            respond: (status, body = '<html>') =>
                handlers.error?.({
                    response: { status },
                    body,
                    preventDefault: () => (prevented = true),
                }),
            networkFailure: () =>
                handlers.failure?.({ error: new TypeError('Failed to fetch') }),
            succeed: () => handlers.success?.({ payload: {} }),
            get prevented() {
                return prevented
            },
        }
    }

    return { alert, send }
}

for (const [status, kind] of [
    [419, 'session_expired'],
    [401, 'session_expired'],
    [500, 'server_error'],
    [502, 'server_error'],
    [503, 'server_error'],
    [403, 'forbidden'],
    [409, 'rejected'],
    [422, 'rejected'],
    [404, 'rejected'],
]) {
    test(`a ${status} response to the editor shows the ${kind} message and suppresses Livewire's own dialog`, () => {
        const { alert, send } = setup()
        const message = send(COMPONENT)

        message.respond(status)

        assert.equal(message.prevented, true)
        assert.equal(alert.textContent, messages[kind])
        assert.equal(alert.hidden, false)
    })
}

test('a network failure (Livewire reports it as 503 with no body) shows the unreachable message', () => {
    const { alert, send } = setup()

    send(COMPONENT).networkFailure()

    assert.equal(alert.textContent, messages.unreachable)
    assert.equal(alert.hidden, false)
})

test('a 503 that has a body is a server error, not an offline browser', () => {
    const { alert, send } = setup()

    send(COMPONENT).respond(503, '<html>Service unavailable</html>')

    assert.equal(alert.textContent, messages.server_error)
})

test('the notice goes away once a later editor request succeeds', () => {
    const { alert, send } = setup()

    send(COMPONENT).respond(500)
    send(COMPONENT).succeed()

    assert.equal(alert.hidden, true)
    assert.equal(alert.textContent, '')
})

test('leaves another component alone when it fails', () => {
    const { alert, send } = setup()
    const other = send('some-other.component')

    other.respond(500)
    other.networkFailure()

    assert.equal(other.prevented, false)
    assert.equal(alert.hidden, true)
    assert.equal(alert.textContent, '')
})

test('another component succeeding does not clear the notice for a failed editor save', () => {
    const { alert, send } = setup()

    send(COMPONENT).respond(419)
    send('some-other.component').succeed()

    assert.equal(alert.hidden, false)
    assert.equal(alert.textContent, messages.session_expired)
})

test('does nothing when the shell has no notice element', () => {
    const document = { querySelector: () => null, addEventListener: () => {} }

    assert.doesNotThrow(() =>
        new Function('document', 'window', source)(document, {}),
    )
})
