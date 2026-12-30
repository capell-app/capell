import assert from 'node:assert/strict'
import test from 'node:test'
import heartbeatSource from '../../resources/js/components/content-lock-heartbeat.js'

const flush = async () => {
    await new Promise((resolve) => setTimeout(resolve, 0))
    await new Promise((resolve) => setTimeout(resolve, 0))
}

const OK = { ok: true, status: 200 }
const HELD_BY_SOMEONE_ELSE = { ok: false, status: 409 }
const SIGNED_OUT = { ok: false, status: 419 }
const SERVER_ERROR = { ok: false, status: 500 }
const PAGE_DELETED = { ok: false, status: 404 }

// A control in the form, with the parts of an element that locking reads and writes.
function control(tag, attributes = {}) {
    const dataset = {}
    const attributeName = (key) =>
        `data-${key.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`)}`

    return {
        dataset,
        ...(tag === 'div' ? {} : { disabled: false }),
        closest: () => null,
        getAttribute: (name) => attributes[name] ?? null,
        hasAttribute: (name) => name in attributes,
        setAttribute: (name, value) => (attributes[name] = value),
        // Understands the two selector shapes the component uses: a tag, or an attribute.
        matches: (selector) =>
            selector.split(',').some((part) => {
                const [, name, , value] =
                    part.trim().match(/^\[([\w-]+)(="(.*)")?\]$/) ?? []

                if (name === undefined) return part.trim() === tag

                const all = { ...attributes }
                for (const [key, kept] of Object.entries(dataset))
                    all[attributeName(key)] = kept

                return (
                    name in all && (value === undefined || all[name] === value)
                )
            }),
    }
}

// Opens the editor on a form with a title and a main text box. `answer` holds what
// the next check gets back: a response, or 'offline' for a request that never arrives.
async function openEditor(factory, first = OK) {
    const title = control('input')
    const text = control('div', { contenteditable: 'true' })
    const form = {
        ...control('form'),
        addEventListener() {},
        removeAttribute() {},
        toggleAttribute() {},
        querySelector: () => null,
        querySelectorAll: (selector) =>
            [title, text].filter((element) => element.matches(selector)),
    }
    const previous = {
        window: globalThis.window,
        document: globalThis.document,
    }
    const server = { answer: first }

    globalThis.window = {
        fetch: async (url, { headers }) => {
            server.headers = headers
            if (server.answer === 'offline')
                throw new TypeError('Failed to fetch')

            return server.answer
        },
        setInterval: () => {
            server.asking = true
            return 1
        },
        clearInterval: () => (server.asking = false),
        setTimeout: () => 1,
        clearTimeout() {},
        addEventListener() {},
    }
    const notice = { dataset: { check: '/admin/signed-in-again?person=me' } }
    globalThis.document = {
        querySelector: (selector) =>
            selector === '[data-capell-signed-out]' ? notice : form,
        forms: [],
    }

    const component = Object.assign(
        factory({ heartbeatUrl: 'https://admin.test/heartbeat' }),
        { $nextTick: (callback) => callback() },
    )
    component.init()
    await flush()

    return {
        component,
        asksOnItsOwn: () => server.asking,
        asksAs: () => server.headers['X-Capell-Person'],
        canType: () =>
            text.getAttribute('contenteditable') === 'true' && !title.disabled,
        async check(answer) {
            server.answer = answer
            component.heartbeat()
            await flush()
        },
        restore() {
            globalThis.window = previous.window
            globalThis.document = previous.document
        },
    }
}

const published =
    await import('../../publishes/build/js/components/content-lock-heartbeat.js')

for (const [label, factory] of [
    ['source', heartbeatSource],
    ['published', published.default],
]) {
    const inEditor = (name, first, callback) =>
        test(`${label}: ${name}`, async () => {
            const editor = await openEditor(factory, first)
            try {
                await callback(editor)
            } finally {
                editor.restore()
            }
        })

    inEditor(
        'asks in the name of the person the page was drawn for, and stays shut when that is somebody else',
        OK,
        async (editor) => {
            assert.equal(editor.asksAs(), 'me')

            await editor.check(SIGNED_OUT)
            await editor.check(SIGNED_OUT)

            assert.equal(editor.canType(), false)
            assert.equal(editor.component.signedOut, true)
        },
    )

    inEditor(
        'the main text box can be typed in again once the connection is back',
        OK,
        async (editor) => {
            await editor.check('offline')
            await editor.check('offline')
            assert.equal(editor.canType(), false)
            assert.equal(editor.component.heartbeatUnavailable, true)

            await editor.check(OK)
            assert.equal(editor.canType(), true)
            assert.equal(editor.component.readOnly, false)

            // And again, so nothing is left behind from the first time.
            await editor.check('offline')
            await editor.check('offline')
            assert.equal(editor.canType(), false)
            await editor.check(OK)
            assert.equal(editor.canType(), true)
        },
    )

    for (const failure of ['offline', SERVER_ERROR]) {
        inEditor(
            `one failed check (${failure.status ?? failure}) leaves the editor open`,
            OK,
            async (editor) => {
                await editor.check(failure)
                assert.equal(editor.canType(), true)
                assert.equal(editor.component.readOnly, false)

                // A good check in between starts the count again.
                await editor.check(OK)
                await editor.check(failure)
                assert.equal(editor.canType(), true)

                await editor.check(failure)
                assert.equal(editor.canType(), false)
            },
        )
    }

    inEditor(
        'a deleted page is said to be deleted, and is not asked about for ever',
        OK,
        async (editor) => {
            assert.equal(editor.asksOnItsOwn(), true)
            await editor.check(PAGE_DELETED)
            assert.equal(editor.asksOnItsOwn(), true)

            await editor.check(PAGE_DELETED)
            assert.equal(editor.asksOnItsOwn(), false)
            assert.equal(editor.canType(), false)
            assert.equal(editor.component.pageGone, true)

            // Restored meanwhile: the next good answer opens the editor again.
            await editor.check(OK)
            assert.equal(editor.asksOnItsOwn(), true)
            assert.equal(editor.canType(), true)
            assert.equal(editor.component.pageGone, false)
        },
    )

    inEditor(
        'a lost connection keeps being asked about',
        OK,
        async (editor) => {
            await editor.check('offline')
            await editor.check('offline')
            assert.equal(editor.asksOnItsOwn(), true)
            assert.equal(editor.component.pageGone, false)
        },
    )

    inEditor(
        'the editor stops at once when somebody else holds the page',
        OK,
        async (editor) => {
            await editor.check(HELD_BY_SOMEONE_ELSE)
            assert.equal(editor.canType(), false)
            assert.equal(editor.component.conflict, true)
        },
    )

    inEditor(
        'a page somebody else holds stays closed through a dropped connection',
        HELD_BY_SOMEONE_ELSE,
        async (editor) => {
            await editor.check('offline')
            assert.equal(editor.canType(), false)
            assert.equal(editor.component.conflict, true)

            await editor.check('offline')
            await editor.check(HELD_BY_SOMEONE_ELSE)
            assert.equal(editor.canType(), false)
            assert.equal(editor.component.conflict, true)
        },
    )

    inEditor(
        'signing out stops the editor at once and does not promise a reconnection',
        OK,
        async (editor) => {
            await editor.check(SIGNED_OUT)
            assert.equal(editor.canType(), false)
            assert.equal(editor.component.signedOut, true)

            // Losing the connection too does not turn it into "your text is kept here".
            await editor.check('offline')
            await editor.check('offline')
            assert.equal(editor.component.signedOut, true)
        },
    )
}
