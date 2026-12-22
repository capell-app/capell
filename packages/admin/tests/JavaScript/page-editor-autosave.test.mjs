import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const view = readFileSync(
    new URL(
        '../../resources/views/filament/pages/page-editor-autosave.blade.php',
        import.meta.url,
    ),
    'utf8',
)
const attribute = (name) => view.match(new RegExp(`\\s${name}="([^"]*)"`))[1]

/** Runs the view's own script against a stand-in page, and counts the autosaves it asks for. */
const editor = (t, { framed = false } = {}) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })

    const listeners = {}
    const page = {
        addEventListener: (name, listener) => (listeners[name] = listener),
        querySelector: () => (framed ? {} : null),
        visibilityState: 'visible',
    }
    let changed
    const $wire = {
        id: 'editor',
        data: { text: 'Published' },
        saves: 0,
        __instance: { canonical: { data: { text: 'Published' } } },
        autosave() {
            this.saves++

            return Promise.resolve()
        },
        $watch: (name, callback) => (changed = callback),
    }
    const state = new Function('$wire', `return (${attribute('x-data')})`)(
        $wire,
    )
    const scope = new Function(
        'state',
        '$wire',
        '$el',
        'document',
        '$event',
        'code',
        'with (state) { return eval(code) }',
    )
    const run = (code, $event) =>
        scope(state, $wire, { closest: () => page }, page, $event, code)
    run(attribute('x-init'))

    return {
        $wire,
        state,
        hide() {
            page.visibilityState = 'hidden'
            listeners.visibilitychange()
        },
        free: () => run(attribute('x-on:content-lock-free.window')),
        fire: (name, inside = '.fi-fo-rich-editor') =>
            listeners[name]({
                target: {
                    closest: (selector) => selector.includes(inside),
                },
            }),
        command: (livewireId) =>
            run(attribute('x-on:run-rich-editor-commands.window'), {
                detail: { livewireId },
            }),
        change: (text) => {
            $wire.data = { text }
            changed()
        },
        wait: () => t.mock.timers.tick(3000),
    }
}

test('typing saves the draft once it stops', (t) => {
    const page = editor(t)
    page.fire('input')
    t.mock.timers.tick(2000)
    page.fire('input')
    t.mock.timers.tick(2000)
    assert.equal(page.$wire.saves, 0)
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('an image or link added last saves the draft', (t) => {
    const page = editor(t)
    page.command('another editor')
    page.wait()
    assert.equal(page.$wire.saves, 0)

    page.command('editor')
    page.wait()
    assert.equal(page.$wire.saves, 1)

    page.fire('rich-editor-uploaded-file')
    page.wait()
    assert.equal(page.$wire.saves, 2)
})

test('a format, a paste or a key that changes the text saves the draft', (t) => {
    const page = editor(t)

    for (const [count, name] of [
        'click',
        'paste',
        'cut',
        'drop',
        'keydown',
    ].entries()) {
        page.fire(name)
        page.change(`Changed by ${name}`)
        page.wait()
        assert.equal(page.$wire.saves, count + 1, name)
    }
})

test('moving around the text saves nothing', (t) => {
    const page = editor(t)
    page.fire('keydown')
    page.fire('click')
    page.wait()
    assert.equal(page.$wire.saves, 0)
})

test('a key pressed while typing waits to be saved does not lose the typing', (t) => {
    const page = editor(t)
    page.change('Typed')
    page.fire('input')
    page.fire('keydown')
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('a dialog or the publish menu saves nothing', (t) => {
    const page = editor(t)

    for (const name of ['input', 'change', 'click', 'keydown']) {
        page.fire(name, '.fi-modal')
        page.change(`Changed by ${name}`)
        page.wait()
    }

    assert.equal(page.$wire.saves, 0)
})

test('text typed in the TinyMCE frame saves the draft, and text from the server does not', (t) => {
    const page = editor(t, { framed: true })
    page.change('Published')
    page.wait()
    assert.equal(page.$wire.saves, 0)

    page.change('Typed in the frame')
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('leaving the text box or the tab saves at once, and only once', async (t) => {
    const page = editor(t)
    page.fire('input')
    page.fire('focusout')
    assert.equal(page.$wire.saves, 1)
    page.fire('focusout')
    page.wait()
    assert.equal(page.$wire.saves, 1)

    page.fire('input')
    page.hide()
    assert.equal(page.$wire.saves, 2)
})

test('leaving the text box after moving around it saves nothing', (t) => {
    const page = editor(t)
    page.fire('keydown')
    page.fire('focusout')
    page.wait()
    assert.equal(page.$wire.saves, 0)
})

test('a refused save is not called saved, and is tried again once the page is free', async (t) => {
    const page = editor(t)
    page.free()
    assert.equal(page.$wire.saves, 0)

    page.$wire.notSavedBecauseOf = 'Sam'
    page.fire('input')
    page.fire('focusout')
    await new Promise(setImmediate)
    assert.equal(page.state.unsaved, true)

    page.$wire.notSavedBecauseOf = null
    page.free()
    await new Promise(setImmediate)
    assert.equal(page.$wire.saves, 2)
    assert.equal(page.state.unsaved, false)
})
