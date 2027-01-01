import assert from 'node:assert/strict'
import test from 'node:test'
import { keepWordsWhenSignedOut } from '../../resources/js/filament/keep-words-when-signed-out.js'

const SIGN_IN = 'https://site.test/admin/login'

/** The page of a form, as far as the script looks at it. */
function form({ isPageEditor = false, answers = [] } = {}) {
    const parts = ['out', 'other', 'again'].map((state) => ({
        dataset: { capellWhen: state },
        hidden: true,
    }))
    const notice = {
        hidden: true,
        dataset: { check: '/admin/signed-in-again?person=me', signIn: SIGN_IN },
        querySelectorAll: () => parts,
    }
    const meta = {
        content: 'old',
        setAttribute: (name, value) => (meta[name] = value),
    }
    const listeners = {}
    const events = []
    const page = {
        defaultView: {
            addEventListener() {},
            dispatchEvent: (event) => events.push(event.type),
        },
        addEventListener: (name, callback) => (listeners[name] = callback),
        querySelector: (selector) =>
            ({
                '[data-capell-signed-out]': notice,
                '[data-capell-content-lock-notices]': isPageEditor ? {} : null,
                'meta[name="csrf-token"]': meta,
            })[selector] ?? null,
        querySelectorAll: () => [],
    }
    const asked = []
    const cancelled = []
    const held = []
    const headers = {}
    globalThis.fetch = async (url) => {
        asked.push(url)
        const answer = answers.shift() ?? { state: 'out', token: null }
        return { ok: true, json: async () => answer }
    }
    let intercept
    keepWordsWhenSignedOut(
        { interceptRequest: (callback) => (intercept = callback) },
        page,
    )

    const send = async (event, details) => {
        const handlers = {}
        let isPrevented = false
        intercept({
            request: {
                options: { headers },
                cancel: () => cancelled.push(event),
                controller: { abort: () => held.push(event) },
            },
            onError: (callback) => (handlers.error = callback),
            onRedirect: (callback) => (handlers.redirect = callback),
            onSuccess: (callback) => (handlers.success = callback),
        })
        handlers[event]?.({
            ...details,
            preventDefault: () => (isPrevented = true),
        })
        await new Promise((resolve) => setImmediate(resolve))
        return isPrevented
    }

    return {
        events,
        asked,
        cancelled,
        held,
        headers,
        meta,
        send,
        comeBack: async () => {
            listeners.visibilitychange()
            await new Promise((resolve) => setImmediate(resolve))
        },
        shown: () =>
            notice.hidden
                ? null
                : parts.find((part) => !part.hidden)?.dataset.capellWhen,
    }
}

for (const status of [401, 419])
    test(`keeps the page as it is when a save is answered ${status}, and says why`, async () => {
        const page = form()

        assert.equal(await page.send('error', { response: { status } }), true)
        assert.equal(page.shown(), 'out')
        assert.equal(page.meta.content, 'old')
    })

test('does not go to the sign-in screen, and goes to any other', async () => {
    const page = form()

    assert.equal(
        await page.send('redirect', { url: 'https://site.test/admin' }),
        false,
    )
    assert.equal(page.shown(), null)
    assert.deepEqual(page.cancelled, [])
    assert.equal(await page.send('redirect', { url: SIGN_IN }), true)
    assert.equal(page.shown(), 'out')
    // Without this the Save button stays busy and cannot be pressed again.
    assert.deepEqual(page.cancelled, ['redirect'])
})

test('takes the new token once the person is signed in again, and the message goes with the next save', async () => {
    const page = form({
        answers: [null, { state: 'again', token: 'new' }],
    })
    await page.send('error', { response: { status: 419 } })

    await page.comeBack()
    assert.equal(page.shown(), 'again')
    assert.equal(page.meta.content, 'new')

    await page.send('success', {})
    assert.equal(page.shown(), null)
})

test('saves nothing in the name of somebody else, and keeps the old token', async () => {
    const page = form({ answers: [{ state: 'other', token: null }] })
    await page.send('error', { response: { status: 419 } })

    assert.equal(page.shown(), 'other')
    assert.equal(page.meta.content, 'old')
    assert.deepEqual(page.held, [])

    await page.send('success', {})
    assert.deepEqual(page.held, ['success'])
    assert.notEqual(page.shown(), null)
})

test('says with every request whom the page was drawn for, in the page editor too', async () => {
    for (const isPageEditor of [false, true]) {
        const page = form({ isPageEditor })
        await page.send('success', {})
        assert.equal(page.headers['X-Capell-Person'], 'me')
    }
})

test('leaves every other failure alone, and lets the page editor say it itself', async () => {
    const page = form()
    assert.equal(await page.send('error', { response: { status: 500 } }), false)
    await page.comeBack()
    assert.deepEqual([page.shown(), page.asked], [null, []])

    const editor = form({ isPageEditor: true })
    assert.equal(
        await editor.send('error', { response: { status: 419 } }),
        true,
    )
    assert.equal(editor.shown(), null)
})

test('the page editor stays too when an answer leads to the sign-in screen, and is told why', async () => {
    const page = form({ isPageEditor: true })

    assert.equal(await page.send('redirect', { url: SIGN_IN }), true)
    assert.deepEqual(page.events, ['capell-signed-out'])
    assert.deepEqual(page.cancelled, ['redirect'])
    assert.equal(page.shown(), null)
})
