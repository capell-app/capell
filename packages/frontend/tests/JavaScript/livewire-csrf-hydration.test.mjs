import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

const source = readFileSync(
    new URL('../../resources/js/livewire-csrf-hydration.js', import.meta.url),
    'utf8',
)

// Mirrors Livewire 4's contract: interceptAction(callback) calls each callback per action with
// {action}, and an action can defer(), then fire() or cancel(); interceptRequest(callback) calls each
// per request with {request, onError}, and an error handler gets {response, preventDefault}.
function fakeLivewire() {
    const actionInterceptors = []
    const requestInterceptors = []

    return {
        interceptAction: (callback) => actionInterceptors.push(callback),
        interceptRequest: (callback) => requestInterceptors.push(callback),
        run() {
            const action = {
                deferred: false,
                fired: 0,
                cancelled: 0,
                defer() {
                    this.deferred = true
                },
                fire() {
                    this.fired++
                },
                cancel() {
                    this.cancelled++
                },
            }
            actionInterceptors.forEach((callback) => callback({ action }))

            return action
        },
        send(status) {
            const request = { options: { headers: {} } }
            let handler = null
            requestInterceptors.forEach((callback) =>
                callback({ request, onError: (cb) => (handler = cb) }),
            )
            let prevented = false
            if (status) {
                handler?.({
                    response: { status },
                    preventDefault: () => (prevented = true),
                })
            }

            return { request, prevented }
        },
    }
}

function page({
    token = 'visitor-token',
    ok = true,
    withMeta = true,
    hostMeta = false,
    livewireFirst = true,
} = {}) {
    const listeners = {}
    const requests = []
    const livewire = fakeLivewire()
    const meta = {
        content: '',
        getAttribute: (name) =>
            name === 'data-livewire-csrf-endpoint'
                ? '/_capell/csrf-token'
                : meta.content,
        setAttribute: (name, value) => {
            if (name === 'content') meta.content = value
        },
    }
    const window = {}
    if (livewireFirst) window.Livewire = livewire
    const document = {
        querySelector: (selector) => {
            if (selector.includes(':not(')) return hostMeta ? {} : null

            return withMeta ? meta : null
        },
        addEventListener: (name, listener) => (listeners[name] = listener),
    }
    let nextToken = token
    const fetch = (url, options) => {
        requests.push({ url, options })
        const issued = nextToken

        return Promise.resolve({
            ok,
            json: () => Promise.resolve({ token: issued }),
        })
    }
    const context = vm.createContext({ window, document, fetch })
    const run = () => vm.runInContext(source, context)
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0))

    run()

    if (!livewireFirst) {
        window.Livewire = livewire
        listeners['livewire:init']?.()
    }

    return {
        meta,
        requests,
        listeners,
        livewire,
        run,
        settle,
        issue: (value) => (nextToken = value),
    }
}

test('makes no request on page load, so a visit that never writes costs nothing', async () => {
    const p = page()
    await p.settle()

    assert.equal(p.requests.length, 0)
    assert.equal(p.meta.content, '')
})

test('holds the first action until the visitor token arrives, then fires it', async () => {
    const p = page()
    const action = p.livewire.run()

    assert.equal(action.deferred, true)
    assert.equal(action.fired, 0)

    await p.settle()

    assert.equal(p.requests.length, 1)
    assert.equal(p.requests[0].url, '/_capell/csrf-token')
    assert.equal(p.requests[0].options.credentials, 'same-origin')
    assert.equal(p.meta.content, 'visitor-token')
    assert.equal(action.fired, 1)
    assert.equal(action.cancelled, 0)
})

test('shares one request between actions that fire together, and holds none afterwards', async () => {
    const p = page()
    const first = p.livewire.run()
    const second = p.livewire.run()
    await p.settle()

    assert.equal(p.requests.length, 1)
    assert.equal(first.fired + second.fired, 2)

    const third = p.livewire.run()

    assert.equal(third.deferred, false)
    assert.equal(p.requests.length, 1)
})

test('works when Livewire starts after the script', async () => {
    const p = page({ livewireFirst: false })
    const action = p.livewire.run()
    await p.settle()

    assert.equal(action.fired, 1)
})

test('cancels an action when the token request fails, and asks again for the next one', async () => {
    const p = page({ ok: false })
    const action = p.livewire.run()
    await p.settle()

    assert.equal(action.cancelled, 1)
    assert.equal(action.fired, 0)

    p.livewire.run()
    await p.settle()

    assert.equal(p.requests.length, 2)
})

test('sends the token with each update request', async () => {
    const p = page()
    p.livewire.run()
    await p.settle()

    assert.equal(
        p.livewire.send().request.options.headers['X-CSRF-TOKEN'],
        'visitor-token',
    )
})

test('refetches the token after a 419 so the next attempt works', async () => {
    const p = page()
    p.livewire.run()
    await p.settle()
    p.issue('renewed-token')

    const { prevented } = p.livewire.send(419)
    await p.settle()

    assert.equal(prevented, true)
    assert.equal(p.requests.length, 2)
    assert.equal(p.meta.content, 'renewed-token')
    assert.equal(p.livewire.run().deferred, false)
})

test('leaves other error statuses to Livewire', async () => {
    const p = page()
    p.livewire.run()
    await p.settle()

    assert.equal(p.livewire.send(500).prevented, false)
    assert.equal(p.requests.length, 1)
})

test('puts the token back after wire:navigate swaps the head for an empty one', async () => {
    const p = page()
    p.livewire.run()
    await p.settle()
    p.meta.content = ''

    p.listeners['livewire:navigated']()

    assert.equal(p.meta.content, 'visitor-token')
    assert.equal(p.requests.length, 1)
})

test('runs once per page load however many times wire:navigate re-runs it', async () => {
    const p = page()
    p.run()
    p.run()
    const action = p.livewire.run()
    await p.settle()

    assert.equal(p.requests.length, 1)
    assert.equal(action.fired, 1)
})

test('does nothing when the host application owns the csrf-token meta tag', async () => {
    const p = page({ hostMeta: true })
    const action = p.livewire.run()
    await p.settle()

    assert.equal(action.deferred, false)
    assert.equal(p.requests.length, 0)
})

test('does nothing on a page without the token meta tag', async () => {
    const p = page({ withMeta: false })
    const action = p.livewire.run()
    await p.settle()

    assert.equal(action.deferred, false)
    assert.equal(p.requests.length, 0)
})
