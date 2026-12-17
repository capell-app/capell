import assert from 'node:assert/strict'
import test from 'node:test'
import heartbeatSource from '../../resources/js/components/content-lock-heartbeat.js'

const flush = async () => {
    await new Promise((resolve) => setTimeout(resolve, 0))
    await new Promise((resolve) => setTimeout(resolve, 0))
}

// Runs the component against a stubbed browser that records window listeners,
// heartbeat requests, release beacons and the heartbeat timer.
async function mount(factory, respond = () => ({ ok: true, status: 200 })) {
    const listeners = {}
    const heartbeats = []
    const beacons = []
    const timers = new Set()
    let nextTimer = 1
    const previous = {
        window: globalThis.window,
        document: globalThis.document,
        navigator: globalThis.navigator,
    }

    globalThis.window = {
        fetch: async (url) => {
            heartbeats.push(url)

            return respond()
        },
        setInterval: () => {
            const id = nextTimer++
            timers.add(id)

            return id
        },
        clearInterval: (id) => timers.delete(id),
        setTimeout: () => 1,
        clearTimeout() {},
        addEventListener: (name, callback) => {
            ;(listeners[name] ??= []).push(callback)
        },
    }
    Object.defineProperty(globalThis, 'navigator', {
        value: { sendBeacon: (url) => beacons.push(url) > 0 },
        configurable: true,
        writable: true,
    })
    globalThis.document = { querySelector: () => null, forms: [] }

    const component = Object.assign(
        factory({
            heartbeatUrl: 'https://admin.test/heartbeat',
            releaseUrl: 'https://admin.test/release',
        }),
        { $nextTick: (callback) => callback() },
    )
    component.init()
    await flush()

    return {
        component,
        heartbeats,
        beacons,
        timers,
        async fire(name, event = {}) {
            for (const callback of listeners[name] ?? []) callback(event)
            await flush()
        },
        restore() {
            globalThis.window = previous.window
            globalThis.document = previous.document
            if (previous.navigator === undefined) delete globalThis.navigator
            else
                Object.defineProperty(globalThis, 'navigator', {
                    value: previous.navigator,
                    configurable: true,
                    writable: true,
                })
        },
    }
}

const sources = [['source', heartbeatSource]]
try {
    const published =
        await import('../../publishes/build/js/components/content-lock-heartbeat.js')
    sources.push(['published', published.default])
} catch {
    // The published bundle is checked separately.
}

for (const [label, factory] of sources) {
    test(`${label}: starting to close the tab and staying keeps the lock`, async () => {
        const m = await mount(factory)
        try {
            await m.fire('beforeunload')

            assert.deepEqual(m.beacons, [])
            assert.equal(m.component.released, false)
            assert.equal(m.timers.size, 1)

            m.component.heartbeat()
            await flush()
            assert.equal(m.heartbeats.length, 2)
        } finally {
            m.restore()
        }
    })

    test(`${label}: leaving the page releases the lock`, async () => {
        const m = await mount(factory)
        try {
            await m.fire('pagehide', { persisted: false })

            assert.deepEqual(m.beacons, ['https://admin.test/release'])
            assert.equal(m.component.released, true)
            assert.equal(m.timers.size, 0)
        } finally {
            m.restore()
        }
    })

    test(`${label}: coming back from the back-forward cache takes the lock again`, async () => {
        const m = await mount(factory)
        try {
            await m.fire('pagehide', { persisted: true })
            assert.equal(m.component.released, true)

            await m.fire('pageshow', { persisted: true })

            assert.equal(m.component.released, false)
            assert.equal(m.timers.size, 1)
            assert.equal(m.heartbeats.length, 2)
            assert.equal(m.component.readOnly, false)

            // Leaving again releases the lock taken back.
            await m.fire('pagehide', { persisted: false })
            assert.equal(m.beacons.length, 2)
        } finally {
            m.restore()
        }
    })

    test(`${label}: coming back after another editor took the page opens it read-only`, async () => {
        const responses = [
            { ok: true, status: 200 },
            { ok: false, status: 409 },
        ]
        const m = await mount(factory, () => responses.shift())
        try {
            await m.fire('pagehide', { persisted: true })
            await m.fire('pageshow', { persisted: true })

            assert.equal(m.component.conflict, true)
            assert.equal(m.component.readOnly, true)
            assert.equal(m.component.canRequestTakeover, true)
        } finally {
            m.restore()
        }
    })

    test(`${label}: a first page load does not send a second heartbeat`, async () => {
        const m = await mount(factory)
        try {
            await m.fire('pageshow', { persisted: false })

            assert.equal(m.heartbeats.length, 1)
            assert.equal(m.timers.size, 1)
        } finally {
            m.restore()
        }
    })
}
