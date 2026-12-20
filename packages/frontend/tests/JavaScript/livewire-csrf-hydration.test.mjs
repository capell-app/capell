import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

const source = readFileSync(
    new URL('../../resources/js/livewire-csrf-hydration.js', import.meta.url),
    'utf8',
)

function page({ token = 'visitor-token', ok = true, withMeta = true } = {}) {
    const listeners = {}
    const requests = []
    const meta = {
        content: '',
        getAttribute: (name) =>
            name === 'data-csrf-endpoint'
                ? '/_capell/csrf-token'
                : meta.content,
        setAttribute: (name, value) => {
            if (name === 'content') meta.content = value
        },
    }
    const window = {}
    const document = {
        querySelector: () => (withMeta ? meta : null),
        addEventListener: (name, listener) => (listeners[name] = listener),
    }
    const fetch = (url, options) => {
        requests.push({ url, options })

        return Promise.resolve({ ok, json: () => Promise.resolve({ token }) })
    }
    const context = vm.createContext({ window, document, fetch })
    const run = () => vm.runInContext(source, context)
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0))

    return { meta, requests, listeners, run, settle }
}

test('fills the empty meta token from the endpoint with the visitor session', async () => {
    const p = page()
    p.run()
    await p.settle()

    assert.equal(p.requests.length, 1)
    assert.equal(p.requests[0].url, '/_capell/csrf-token')
    assert.equal(p.requests[0].options.credentials, 'same-origin')
    assert.equal(p.meta.content, 'visitor-token')
})

test('runs once per page load however many times wire:navigate re-runs it', async () => {
    const p = page()
    p.run()
    p.run()
    p.run()
    await p.settle()

    assert.equal(p.requests.length, 1)
})

test('puts the token back after wire:navigate swaps the head for an empty one', async () => {
    const p = page()
    p.run()
    await p.settle()
    p.meta.content = ''

    p.listeners['livewire:navigated']()

    assert.equal(p.meta.content, 'visitor-token')
    assert.equal(p.requests.length, 1)
})

test('asks again on the next navigation after a failed request', async () => {
    const p = page({ ok: false })
    p.run()
    await p.settle()

    assert.equal(p.meta.content, '')

    p.listeners['livewire:navigated']()
    await p.settle()

    assert.equal(p.requests.length, 2)
})

test('does nothing on a page without the token meta tag', async () => {
    const p = page({ withMeta: false })
    p.run()
    await p.settle()

    assert.equal(p.requests.length, 0)
})
