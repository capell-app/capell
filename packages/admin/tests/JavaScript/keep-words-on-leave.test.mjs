import assert from 'node:assert/strict'
import test from 'node:test'
import { keepWordsOnLeave } from '../../resources/js/filament/keep-words-on-leave.js'

function leave(elements, method) {
    const sent = []
    const page = {
        defaultView: {
            livewireScriptConfig: { uri: '/livewire/update', csrf: 'config' },
            fetch: async (url, options) => sent.push([url, options]),
        },
        querySelector: (selector) => elements[selector] ?? null,
    }
    const wire = {
        __instance: {
            getEncodedSnapshotWithLatestChildrenMergedIn: () => 'snapshot',
            getUpdates: () => ({ 'data.name': 'Last words' }),
        },
    }

    assert.equal(keepWordsOnLeave(wire, method, page), true)

    return sent
}

test('words typed just before a tab closes go in a request that outlives the tab', () => {
    const [[url, options]] = leave(
        {
            'meta[name="csrf-token"]': { content: 'page' },
            '[data-update-uri]': { dataset: { updateUri: '/own/update' } },
        },
        'autosave',
    )
    const body = JSON.parse(options.body)

    assert.equal(url, '/own/update')
    assert.equal(options.keepalive, true)
    assert.equal(body._token, 'page')
    assert.deepEqual(body.components, [
        {
            snapshot: 'snapshot',
            updates: { 'data.name': 'Last words' },
            calls: [{ method: 'autosave', params: [], metadata: {} }],
        },
    ])
})

test('a form that keeps itself when it changes is sent without a call', () => {
    const [[url, options]] = leave({})
    const body = JSON.parse(options.body)

    assert.equal(url, '/livewire/update')
    assert.equal(body._token, 'config')
    assert.deepEqual(body.components[0].calls, [])
})

test('a page without the form sends nothing', () => {
    assert.equal(
        keepWordsOnLeave(undefined, 'autosave', { defaultView: {} }),
        false,
    )
})
