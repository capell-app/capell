import assert from 'node:assert/strict'
import test from 'node:test'
import heartbeatSource from '../../resources/js/components/content-lock-heartbeat.js'
import published from '../../publishes/build/js/components/content-lock-heartbeat.js'

let opened = 0
const settle = () => new Promise((resolve) => setTimeout(resolve, 0))

/**
 * A page somebody has open, and a server that knows who holds it: null, "author" or "editor". A check of the
 * author's tab takes a page nobody holds, as the real one does.
 */
async function open(t, factory) {
    const previous = Object.getOwnPropertyDescriptors(globalThis)
    const server = { holder: null, waits: null }
    const listeners = {}
    globalThis.window = {
        localStorage: null,
        fetch: async (url) => {
            await server.waits
            if (url === '/release') {
                if (server.holder === 'author') server.holder = null
                return { ok: true, status: 200 }
            }
            server.holder ??= 'author'
            return server.holder === 'author'
                ? { ok: true, status: 200 }
                : {
                      ok: false,
                      status: 409,
                      json: async () => ({ holder: 'Ed Editor' }),
                  }
        },
        setInterval: (beat) => {
            server.beat = beat
            return 1
        },
        clearInterval: () => (server.beat = null),
        setTimeout: () => 1,
        clearTimeout() {},
        addEventListener() {},
    }
    const form = {
        addEventListener: (name, listener) => (listeners[name] = listener),
        toggleAttribute() {},
        setAttribute() {},
        removeAttribute() {},
        querySelector: () => null,
        querySelectorAll: () => [],
    }
    globalThis.document = { querySelector: () => form, forms: [] }
    t.after(() => {
        for (const name of ['window', 'document'])
            if (previous[name])
                Object.defineProperty(globalThis, name, previous[name])
            else delete globalThis[name]
    })
    const commits = []
    const $wire = {
        $id: `page-${++opened}`,
        data: { title: 'Page' },
        looks: 0,
        lookForNewerSave() {
            this.looks++
        },
        $hook: (name, callback) => commits.push(callback),
    }
    const draw = async () => {
        const drawn = Object.assign(
            factory({
                heartbeatUrl: '/heartbeat',
                releaseUrl: '/release',
                contentLockHeldByMessage: ':name is editing this page',
            }),
            { $wire, $nextTick: (callback) => callback(), $dispatch() {} },
        )
        drawn.init()
        await settle()

        return drawn
    }
    const component = await draw()

    return {
        component,
        server,
        $wire,
        /** The page draws this part of itself again, as it does after a button. */
        drawAgain: async (drawn) => {
            drawn.destroy()

            return draw()
        },
        type: async (title) => {
            $wire.data = { title }
            listeners.input()
            await settle()
        },
        /** A list or a switch that a script fills again tells the form of it, as somebody who chooses does. */
        tell: async (event) => {
            listeners.change(event)
            await settle()
        },
        /** Any answer of the server to this tab, such as the one to a button. */
        answered: async () => {
            for (const commit of commits)
                commit({
                    commit: { calls: [] },
                    succeed: (callback) => callback(),
                })
            await settle()
        },
    }
}

for (const [label, factory] of [
    ['source', heartbeatSource],
    ['published', published],
]) {
    test(`${label}: a page sent for review is free for somebody else while the tab stays open`, async (t) => {
        const { component, server, answered } = await open(t, factory)
        assert.equal(server.holder, 'author')

        await component.letGoOfPage()
        await answered()
        server.beat?.()
        await settle()

        assert.equal(server.holder, null)
        assert.equal(component.readOnly, false)
    })

    test(`${label}: a check that was under way does not take the page again`, async (t) => {
        const { component, server } = await open(t, factory)
        let arrive
        server.waits = new Promise((resolve) => (arrive = resolve))
        component.heartbeat()
        const isLetGo = component.letGoOfPage()
        arrive()
        await isLetGo

        assert.equal(server.holder, null)
    })

    test(`${label}: a page that was let go stays free when this part of it is drawn again, every time`, async (t) => {
        const page = await open(t, factory)
        let { component } = page

        for (const words of ['More words', 'Even more words']) {
            await component.letGoOfPage()
            component = await page.drawAgain(component)
            await page.answered()
            page.server.beat?.()
            await settle()
            assert.equal(page.server.holder, null)

            await page.type(words)
            assert.equal(page.server.holder, 'author')
        }
    })

    test(`${label}: a field that a script fills with the same words does not take the page back`, async (t) => {
        const page = await open(t, factory)
        await page.component.letGoOfPage()
        await page.tell({ isTrusted: false })
        assert.equal(page.server.holder, null)

        // The same from a person is typing.
        await page.tell({ isTrusted: true })
        assert.equal(page.server.holder, 'author')
    })

    test(`${label}: typing on takes the page back, or says who has it and keeps the words`, async (t) => {
        const page = await open(t, factory)
        await page.component.letGoOfPage()
        await page.type('More words')
        assert.equal(page.server.holder, 'author')
        assert.equal(page.$wire.looks, 1)

        await page.component.letGoOfPage()
        page.server.holder = 'editor'
        await page.type('Even more words')

        assert.equal(page.server.holder, 'editor')
        assert.equal(page.component.readOnly, true)
        assert.equal(
            page.component.contentLockReadOnlyMessage,
            'Ed Editor is editing this page',
        )
        assert.equal(page.$wire.data.title, 'Even more words')
    })

    test(`${label}: a choice that is no typing takes the page back too`, async (t) => {
        const { component, server, $wire, answered } = await open(t, factory)
        await component.letGoOfPage()
        $wire.data = { title: 'Page', layout: 2 }
        await answered()

        assert.equal(server.holder, 'author')
    })
}
