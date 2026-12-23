import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import heartbeat from '../../resources/js/components/content-lock-heartbeat.js'
import published from '../../publishes/build/js/components/content-lock-heartbeat.js'

const view = await readFile(
    new URL(
        '../../resources/views/components/content-lock-heartbeat.blade.php',
        import.meta.url,
    ),
    'utf8',
)

/** Whether the part of the page marked `data-<name>` shows, by its own x-show, for this script. */
function shows(name, component) {
    const tag = view.split('<div').find((part) => part.includes(`data-${name}`))
    assert.ok(tag, `the page has a part marked data-${name}`)
    const expression = tag.match(/x-show="([^"]*)"/)?.[1]
    assert.ok(expression, `data-${name} says when it shows`)

    return Boolean(
        new Function('scope', `with (scope) { return (${expression}) }`)(
            component,
        ),
    )
}

const parts = (component) => ({
    notices: shows('capell-content-lock-notices', component),
    reload: shows('capell-content-lock-outdated', component),
})

/** The script as it was before the notices could name the person or keep somebody's words. */
function olderScript(state) {
    const component = heartbeat({})
    for (const name of ['noticeVersion', 'refusal', 'copiedMessage'])
        delete component[name]

    return Object.assign(component, state)
}

for (const [name, factory] of Object.entries({
    source: heartbeat,
    published,
})) {
    test(`${name}: the current script shows its own notices, never the reload sentence`, () => {
        assert.deepEqual(parts(factory({ initialConflict: true })), {
            notices: true,
            reload: false,
        })
        assert.deepEqual(parts(factory({})), { notices: false, reload: false })
    })
}

test('an older script shows only the reload sentence, and only when there is something to say', () => {
    assert.deepEqual(parts(olderScript({ readOnly: true })), {
        notices: false,
        reload: true,
    })
    assert.deepEqual(parts(olderScript({ localDraftAvailable: true })), {
        notices: false,
        reload: true,
    })
    assert.deepEqual(parts(olderScript({})), { notices: false, reload: false })
})
