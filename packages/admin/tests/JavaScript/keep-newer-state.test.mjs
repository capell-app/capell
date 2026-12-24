import assert from 'node:assert/strict'
import test from 'node:test'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'
import { keepNewerState } from '../../resources/js/filament/keep-newer-state.js'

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
    let intercept
    let answered = () => {}
    const component = {
        id: 'editor',
        snapshotEncoded: snapshot('editor', { mountedActions: [] }),
    }
    const message = {
        component,
        updates: { 'data.name': 'Typed' },
        isAsync: () => isAsync,
    }
    install({ interceptRequest: (callback) => (intercept = callback) })
    const answer = {
        components: [
            { snapshot: component.snapshotEncoded, effects },
            { snapshot: snapshot('another', {}), effects: {} },
        ],
    }
    intercept({
        request: { messages: new Set([message]) },
        onSuccess: (callback) => (answered = callback),
    })

    return {
        component,
        message,
        arrive() {
            answered({ json: answer })
            return JSON.parse(answer.components[0].snapshot).data
        },
    }
}

const fromBundle = (Livewire) =>
    vm.runInNewContext(published, {
        window: { Livewire },
        document: { addEventListener() {} },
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
    listeners['livewire:init']()

    assert.equal(installed, 1)
})
