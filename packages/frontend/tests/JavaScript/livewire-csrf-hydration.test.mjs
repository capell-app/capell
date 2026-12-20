import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

const source = readFileSync(
    new URL('../../resources/js/livewire-csrf-hydration.js', import.meta.url),
    'utf8',
)

// Mirrors Livewire 4's contract: interceptAction(callback) calls each callback per action with
// {action, onError}, and an action can defer(), then fire(); an error handler gets {response,
// preventDefault}; $wire.$call(name, ...params) makes a new action. interceptRequest(callback) calls
// each per request with {request}. A request refused with a 419 that nobody prevented shows
// Livewire's own "page expired" prompt, which is counted as `prompts`.
function fakeLivewire({ refuse = () => false } = {}) {
    const actionInterceptors = []
    const requestInterceptors = []
    const livewire = {
        prompts: 0,
        sent: [],
        fired: [],
        fireAction: (component, name, params = [], metadata = {}) => {
            livewire.fired.push({ component, name, params, metadata })
            livewire.run(name, params, metadata, component)

            return Promise.resolve()
        },
        interceptAction: (callback) => actionInterceptors.push(callback),
        interceptRequest: (callback) => requestInterceptors.push(callback),
        // A visitor's click: builds the action, runs the interceptors, sends it unless held.
        run(name = 'save', params = [1], metadata = {}, owner = null) {
            const errorHandlers = []
            const component = owner ?? { id: 'component-1' }
            const action = {
                component,
                name,
                params,
                metadata,
                deferred: false,
                fired: 0,
                defer() {
                    this.deferred = true
                },
                fire() {
                    this.fired++
                    livewire.transmit(this, errorHandlers)
                },
            }
            actionInterceptors.forEach((callback) =>
                callback({
                    action,
                    onError: (cb) => errorHandlers.push(cb),
                }),
            )

            if (!action.deferred) {
                action.fire()
            }

            return action
        },
        // What goes over the wire: a request interceptor sets headers, the server may answer 419.
        transmit(action, errorHandlers) {
            const request = { options: { headers: {} } }
            requestInterceptors.forEach((callback) => callback({ request }))
            livewire.sent.push({
                name: action.name,
                headers: request.options.headers,
            })

            const status = refuse(request.options.headers, livewire.sent.length)

            if (!status) {
                return
            }

            let prevented = false
            errorHandlers.forEach((cb) =>
                cb({
                    response: { status },
                    preventDefault: () => (prevented = true),
                }),
            )

            if (!prevented && status === 419) {
                livewire.prompts++
            }
        },
    }

    return livewire
}

function page({
    token = 'visitor-token',
    ok = true,
    hostMeta = false,
    livewireFirst = true,
    endpoint = '/_capell/csrf-token',
    refuse,
} = {}) {
    const listeners = {}
    const requests = []
    const livewire = fakeLivewire({ refuse })
    const metas = []
    const makeMeta = (attributes) => {
        const element = {
            attributes: { ...attributes },
            getAttribute: (name) => element.attributes[name] ?? null,
            setAttribute: (name, value) => (element.attributes[name] = value),
        }

        return element
    }
    if (hostMeta) {
        metas.push(makeMeta({ name: 'csrf-token', content: 'host-token' }))
    }
    const window = {}
    if (livewireFirst) window.Livewire = livewire
    const currentScript = {
        getAttribute: (name) =>
            name === 'data-livewire-csrf-endpoint' ? endpoint : null,
    }
    const document = {
        currentScript,
        head: { appendChild: (element) => metas.push(element) },
        createElement: () => makeMeta({}),
        querySelector: (selector) => {
            if (selector.startsWith('script')) return currentScript
            if (selector.includes(':not(')) {
                return (
                    metas.find(
                        (m) => !m.attributes['data-livewire-csrf-endpoint'],
                    ) ?? null
                )
            }
            if (selector.includes('[data-livewire-csrf-endpoint]')) {
                return (
                    metas.find(
                        (m) => m.attributes['data-livewire-csrf-endpoint'],
                    ) ?? null
                )
            }

            return metas[0] ?? null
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
    const settle = async () => {
        for (let i = 0; i < 5; i++)
            await new Promise((resolve) => setTimeout(resolve, 0))
    }

    run()

    if (!livewireFirst) {
        window.Livewire = livewire
        listeners['livewire:init']?.()
    }

    return {
        metas,
        get meta() {
            return metas.find(
                (m) => m.attributes['data-livewire-csrf-endpoint'],
            )
        },
        requests,
        listeners,
        livewire,
        run,
        settle,
        issue: (value) => (nextToken = value),
        setOk: (value) => {
            ok = value
        },
    }
}

const content = (p) => p.meta.attributes.content

test('makes the meta tag itself and no request on page load, so a visit that never writes costs nothing', async () => {
    const p = page()
    await p.settle()

    assert.equal(p.requests.length, 0)
    assert.equal(p.metas.length, 1)
    assert.equal(p.meta.attributes.name, 'csrf-token')
    assert.equal(content(p), '')
})

test('holds the first action until the visitor token arrives, then sends it with the token', async () => {
    const p = page()
    const action = p.livewire.run()

    assert.equal(action.deferred, true)
    assert.equal(action.fired, 0)

    await p.settle()

    assert.equal(p.requests.length, 1)
    assert.equal(p.requests[0].url, '/_capell/csrf-token')
    assert.equal(p.requests[0].options.credentials, 'same-origin')
    assert.equal(content(p), 'visitor-token')
    assert.equal(action.fired, 1)
    assert.equal(p.livewire.sent[0].headers['X-CSRF-TOKEN'], 'visitor-token')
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

test('does not drop the click when the first token request fails: it is sent, and Livewire shows its expired prompt', async () => {
    const p = page({
        ok: false,
        refuse: (headers) => (headers['X-CSRF-TOKEN'] ? 0 : 419),
    })
    const action = p.livewire.run()
    await p.settle()

    assert.equal(action.fired, 1)
    assert.equal(p.livewire.sent.length, 1)
    assert.equal(p.livewire.prompts, 1)
    // Sent as it was: no second try on top of the failed fetch.
    assert.equal(p.requests.length, 1)
})

test('asks for the token again on the next action after a failed request', async () => {
    const p = page({ ok: false })
    p.livewire.run()
    await p.settle()
    p.setOk(true)

    const next = p.livewire.run()
    await p.settle()

    assert.equal(p.requests.length, 2)
    assert.equal(content(p), 'visitor-token')
    assert.equal(next.fired, 1)
})

test('on a 419, fetches a fresh token and sends the same action once more, with no prompt', async () => {
    let accepted = 'visitor-token'
    const p = page({
        refuse: (headers) => (headers['X-CSRF-TOKEN'] === accepted ? 0 : 419),
    })
    p.livewire.run('save', [7])
    await p.settle()

    // The session expires: the server now accepts only a newly issued token.
    accepted = 'renewed-token'
    p.issue('renewed-token')
    p.livewire.run('save', [8])
    await p.settle()

    assert.deepEqual(
        p.livewire.sent.map((s) => [s.name, s.headers['X-CSRF-TOKEN']]),
        [
            ['save', 'visitor-token'],
            ['save', 'visitor-token'],
            ['save', 'renewed-token'],
        ],
    )
    assert.equal(p.requests.length, 2)
    assert.equal(p.livewire.prompts, 0)
    assert.equal(content(p), 'renewed-token')
})

test('if the replayed action is refused too, leaves it to Livewire: one replay, then the prompt', async () => {
    const p = page({ refuse: () => 419 })
    p.livewire.run()
    await p.settle()

    assert.equal(p.livewire.sent.length, 2)
    assert.equal(p.livewire.prompts, 1)
})

test('if the refetch after a 419 fails, sends the action once more anyway and leaves the prompt to Livewire', async () => {
    const p = page({ refuse: () => 419 })
    p.livewire.run()
    await p.settle()
    const before = p.livewire.sent.length
    p.setOk(false)
    p.livewire.run()
    await p.settle()

    assert.equal(p.livewire.sent.length - before, 2)
    assert.equal(p.livewire.prompts, 2)
})

test('leaves other error statuses to Livewire', async () => {
    const p = page({ refuse: () => 500 })
    p.livewire.run()
    await p.settle()

    assert.equal(p.livewire.sent.length, 1)
    assert.equal(p.requests.length, 1)
    assert.equal(p.livewire.prompts, 0)
})

test('puts the token back, and the meta tag if it was dropped, after wire:navigate swaps the head', async () => {
    const p = page()
    p.livewire.run()
    await p.settle()
    p.metas.length = 0

    p.listeners['livewire:navigated']()

    assert.equal(p.metas.length, 1)
    assert.equal(content(p), 'visitor-token')
    assert.equal(p.requests.length, 1)
})

test('runs once per page load however many times wire:navigate re-runs it', async () => {
    const p = page()
    p.run()
    p.run()
    const action = p.livewire.run()
    await p.settle()

    assert.equal(p.requests.length, 1)
    assert.equal(p.metas.length, 1)
    assert.equal(action.fired, 1)
})

test('does not make a meta tag, hold an action or fetch when the page already has a csrf-token meta tag', async () => {
    const p = page({ hostMeta: true })
    const action = p.livewire.run()
    await p.settle()

    assert.equal(p.metas.length, 1)
    assert.equal(p.metas[0].attributes.content, 'host-token')
    assert.equal(action.deferred, false)
    assert.equal(p.requests.length, 0)
    assert.equal(p.livewire.sent[0].headers['X-CSRF-TOKEN'], undefined)
})

test('does not touch a 419 on a page whose host owns the token', async () => {
    const p = page({ hostMeta: true, refuse: () => 419 })
    p.livewire.run()
    await p.settle()

    assert.equal(p.livewire.sent.length, 1)
    assert.equal(p.livewire.prompts, 1)
    assert.equal(p.requests.length, 0)
})

test('does nothing without an endpoint on its script tag', async () => {
    const p = page({ endpoint: '' })
    const action = p.livewire.run()
    await p.settle()

    assert.equal(p.metas.length, 0)
    assert.equal(action.deferred, false)
    assert.equal(p.requests.length, 0)
})

test('sends the action again with the metadata it had, so islands and renderless calls survive', async () => {
    let accepted = 'visitor-token'
    const p = page({
        refuse: (headers) => (headers['X-CSRF-TOKEN'] === accepted ? 0 : 419),
    })
    const metadata = {
        island: { name: 'results', mode: 'append' },
        async: true,
    }
    p.livewire.run('save', [7], metadata)
    await p.settle()
    accepted = 'renewed-token'
    p.issue('renewed-token')
    const original = p.livewire.run('save', [8], metadata)
    await p.settle()

    assert.equal(p.livewire.fired.length, 1)
    assert.equal(p.livewire.fired[0].component, original.component)
    assert.equal(p.livewire.fired[0].name, 'save')
    assert.deepEqual(p.livewire.fired[0].params, [8])
    assert.deepEqual(p.livewire.fired[0].metadata, metadata)
    assert.equal(p.livewire.prompts, 0)
})

test('sends an action that fires while wire:navigate has removed the meta tag with the token held, and makes the tag again', async () => {
    const p = page()
    p.livewire.run()
    await p.settle()
    p.metas.length = 0

    const action = p.livewire.run('init')

    assert.equal(p.metas.length, 1)
    assert.equal(action.deferred, false)
    assert.equal(
        p.livewire.sent.at(-1).headers['X-CSRF-TOKEN'],
        'visitor-token',
    )
})

test('holds the first action of a navigated-to page whose meta tag is missing and no token is held yet', async () => {
    const p = page()
    p.metas.length = 0

    const action = p.livewire.run('init')

    assert.equal(action.deferred, true)
    assert.equal(p.metas.length, 1)
    await p.settle()
    assert.equal(action.fired, 1)
    assert.equal(p.requests.length, 1)
    assert.equal(p.livewire.sent[0].headers['X-CSRF-TOKEN'], 'visitor-token')
})
