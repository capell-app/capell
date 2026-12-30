import assert from 'node:assert/strict'
import test from 'node:test'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'
import {
    keepNewerState,
    keepWordsOfNewLanguages,
} from '../../resources/js/filament/keep-newer-state.js'

const published = readFileSync(
    new URL(
        '../../publishes/build/js/filament/keep-newer-state.js',
        import.meta.url,
    ),
    'utf8',
)
const snapshot = (id, data) => JSON.stringify({ data, memo: { id } })

/** Livewire as this script meets it: a page editor with one request on its way. */
function editor(install, { isAsync = true, effects = {} } = {}) {
    // The published script listens in more than one way, and each way gets the answer.
    const intercepts = []
    const answered = []
    const component = {
        id: 'editor',
        snapshotEncoded: snapshot('editor', { mountedActions: [] }),
    }
    const message = {
        component,
        updates: { 'data.name': 'Typed' },
        isAsync: () => isAsync,
    }
    install({ interceptRequest: (callback) => intercepts.push(callback) })
    const answer = {
        components: [
            { snapshot: component.snapshotEncoded, effects },
            { snapshot: snapshot('another', {}), effects: {} },
        ],
    }
    for (const intercept of intercepts)
        intercept({
            request: { messages: new Set([message]) },
            onSuccess: (callback) => answered.push(callback),
            onError() {},
            onRedirect() {},
        })

    return {
        component,
        message,
        arrive() {
            for (const callback of answered) callback({ json: answer })
            return JSON.parse(answer.components[0].snapshot).data
        },
    }
}

const fromBundle = (Livewire) =>
    vm.runInNewContext(published, {
        window: { Livewire },
        document: { addEventListener() {}, querySelector: () => null },
    })

for (const [name, install] of [
    ['the script', keepNewerState],
    ['the published script', fromBundle],
]) {
    test(`${name} keeps an open question when the photo box's list comes late`, () => {
        const page = editor(install)
        page.component.snapshotEncoded = snapshot('editor', {
            mountedActions: [{ name: 'resolveStaleAutosave' }],
        })

        assert.deepEqual(page.arrive(), {
            mountedActions: [{ name: 'resolveStaleAutosave' }],
        })
        // What was typed meanwhile is still unsent, so it goes with the next request.
        assert.deepEqual({ ...page.message.updates }, {})
    })

    test(`${name} leaves every other answer as it came`, () => {
        const unchanged = editor(install)
        assert.deepEqual(unchanged.arrive(), { mountedActions: [] })
        assert.deepEqual(unchanged.message.updates, { 'data.name': 'Typed' })

        for (const options of [
            { isAsync: false },
            { effects: { html: '<form></form>' } },
        ]) {
            const page = editor(install, options)
            page.component.snapshotEncoded = snapshot('editor', { newer: true })
            assert.deepEqual(page.arrive(), { mountedActions: [] })
        }
    })
}

const text = (words) => ({
    type: 'doc',
    content: [{ type: 'paragraph', content: [{ type: 'text', text: words }] }],
})

/** A save on its way: what the form held when it left, what was typed since, and the rows the answer brings. */
function answeredSave(install, { sent, typed, saved }) {
    let intercept
    let answered = () => {}
    let synced = () => {}
    const component = { reactive: { data: { translations: sent } } }
    install({
        interceptRequest() {},
        interceptMessage: (callback) => (intercept = callback),
    })
    intercept({
        message: { component },
        onSuccess: (callback) => (answered = callback),
    })
    component.reactive.data.translations = typed
    answered({ onSync: (callback) => (synced = callback) })
    component.reactive.data.translations = saved
    synced()

    return JSON.parse(JSON.stringify(component.reactive.data.translations))
}

for (const [name, install] of [
    ['the script', keepWordsOfNewLanguages],
    ['the published script', fromBundle],
]) {
    const english = { language_id: '1', title: 'Home', meta: {} }
    const row = (words, title = 'Start', meta = {}) => ({
        language_id: '2',
        title,
        content: text(words),
        meta: { slug: 'start', summary: null, ...meta },
    })

    test(`${name} keeps words typed while a language just added is saved`, () => {
        const rows = answeredSave(install, {
            sent: { 'record-1': english, new: row('One.') },
            typed: {
                'record-1': english,
                new: row('One. Two.', 'Start', { summary: 'Short' }),
            },
            saved: {
                'record-1': english,
                'record-2': {
                    ...row('One.', 'Start, trimmed', { slug: 'start-2' }),
                    language_id: 2,
                },
            },
        })

        assert.deepEqual(Object.keys(rows), ['record-1', 'record-2'])
        assert.deepEqual(rows['record-2'].content, text('One. Two.'))
        assert.equal(rows['record-2'].meta.summary, 'Short')
        // What nobody typed in since is as it was saved.
        assert.equal(rows['record-2'].title, 'Start, trimmed')
        assert.equal(rows['record-2'].meta.slug, 'start-2')
    })

    test(`${name} leaves rows alone that were not typed in, deleted or never sent`, () => {
        const saved = { 'record-1': english, 'record-2': row('One.') }

        assert.deepEqual(
            answeredSave(install, {
                sent: { 'record-1': english, new: row('One.') },
                typed: { 'record-1': english, new: row('One.') },
                saved,
            }),
            saved,
        )
        assert.deepEqual(
            answeredSave(install, {
                sent: { 'record-1': english, new: row('One.') },
                typed: { 'record-1': english, new: row('One. Two.') },
                saved: { 'record-1': english },
            }),
            { 'record-1': english },
        )
        assert.deepEqual(
            answeredSave(install, {
                sent: { 'record-1': english },
                typed: { 'record-1': english },
                saved,
            }),
            saved,
        )
    })
}

test('the script waits for Livewire when it is loaded first', () => {
    const listeners = {}
    const context = {
        window: {},
        document: {
            addEventListener: (name, listener) => (listeners[name] = listener),
        },
    }
    vm.runInNewContext(published, context)
    let installed = 0
    context.window.Livewire = { interceptRequest: () => installed++ }
    assert.equal(installed, 0)
    listeners['livewire:init']()

    // One for answers that come late, one for a sign-in that has ended.
    assert.equal(installed, 2)
})
