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
    const watchers = {}
    const closed = []
    let answered
    globalThis.window = {
        dispatchEvent: (event) => {
            assert.equal(event.type, 'close-notification')
            closed.push(event.detail.id)
        },
        Livewire: {
            interceptMessage(callback) {
                callback({ onSuccess: (listener) => (answered = listener) })

                return () => (answered = null)
            },
        },
    }
    const $wire = {
        id: 'editor',
        data: { text: 'Published' },
        saves: 0,
        __instance: { canonical: { data: { text: 'Published' } } },
        autosave() {
            this.saves++

            return Promise.resolve()
        },
        $watch: (name, callback) => (watchers[name] = callback),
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
        closed,
        answer: () => answered?.({ onRender: (callback) => callback() }),
        published(words, id) {
            const earlier = $wire.publishedMessageId ?? null
            $wire.__instance.canonical.data = words
            $wire.publishedMessageId = id
            watchers.publishedMessageId(id, earlier)
            run(attribute('x-on:page-editor-saved.window'))
        },
        notKept: (value) => {
            $wire.wordsAreNotKept = value
            watchers.wordsAreNotKept(value)
        },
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
            watchers.data()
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

test('words the database refused are not called saved, and are tried again', async (t) => {
    const page = editor(t)
    page.$wire.wordsAreNotKept = true
    page.fire('input')
    page.fire('focusout')
    await new Promise(setImmediate)
    assert.equal(page.$wire.saves, 1)
    assert.equal(page.state.unsaved, true)

    t.mock.timers.tick(14000)
    assert.equal(page.$wire.saves, 1)
    page.$wire.wordsAreNotKept = false
    t.mock.timers.tick(1000)
    await new Promise(setImmediate)
    assert.equal(page.$wire.saves, 2)
    assert.equal(page.state.unsaved, false)
})

test('words refused together with a button are tried again too', (t) => {
    const page = editor(t)
    page.notKept(true)
    assert.equal(page.state.unsaved, true)
    t.mock.timers.tick(15000)
    assert.equal(page.$wire.saves, 1)
})

test('an earlier message that the page is published goes once something newer is typed', (t) => {
    const page = editor(t)
    const closed = (message) =>
        page.closed.filter((id) => id === message).length
    page.published({ text: 'Published' }, 'first')
    page.answer()
    assert.equal(closed('first'), 0)

    page.change('Published, and more')
    page.fire('input')
    assert.equal(closed('first'), 1)

    // It arrives late, when something newer is typed already.
    page.answer()
    assert.equal(closed('first'), 2)

    page.published({ text: 'Published, and more' }, 'second')
    page.answer()
    assert.equal(closed('second'), 0)

    page.change('Typed while it was published')
    page.published({ text: 'Published, and more' }, 'third')
    page.answer()
    assert.equal(closed('third'), 1)

    page.state.destroy()
    page.answer()
    assert.equal(closed('third'), 1)
})

test('publishing again without typing puts the next message in the place of the earlier one', (t) => {
    const page = editor(t)
    page.published({ text: 'Published' }, 'first')
    page.answer()
    page.published({ text: 'Published' }, 'second')
    page.answer()
    assert.equal(page.closed.includes('first'), true)
    assert.equal(page.closed.includes('second'), false)
})

test('a message that something was not saved goes once that is no longer true', (t) => {
    const page = editor(t)
    const closed = () => page.closed
    page.$wire.notSavedMessages = {
        'words-not-kept': 'words-second',
        'save-stopped': 'stopped-second',
        'page-save-undone': 'undone-second',
    }
    page.notKept(true)
    assert.deepEqual(closed(), [])

    // The words are kept as a draft now. That a page was not published is still true.
    page.notKept(false)
    assert.deepEqual(closed(), ['words-second'])

    page.published({ text: 'Published' }, 'first')
    assert.deepEqual(closed().slice(1), [
        'stopped-second',
        'undone-second',
        'words-second',
    ])
})

test('words that were published in the meantime are not kept as a draft again', (t) => {
    const page = editor(t)
    page.notKept(true)
    t.mock.timers.tick(10000)
    page.notKept(false)
    t.mock.timers.tick(15000)
    assert.equal(page.$wire.saves, 0)
    assert.equal(page.state.unsaved, false)
})

test('something newer that waits is kept, also when the refused words were published', (t) => {
    const page = editor(t)
    page.notKept(true)
    page.change('Typed after it')
    page.fire('input')
    page.notKept(false)
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('a message that is not shown keeps its place, so the buttons beside it stay where they are', () => {
    const messages = view.slice(view.indexOf('role="status"'))
    assert.doesNotMatch(messages, /x-show|x-cloak/)
    assert.equal(messages.match(/<span/g).length, 4)
    assert.equal(messages.match(/class="invisible"/g).length, 4)
})

test('the badge says exactly one thing at every moment, so it is never empty while somebody types', () => {
    const messages = [
        ...view.matchAll(/x-bind:class="\{ invisible: ! \((.*)\) \}"/g),
    ].map(
        ([, shown]) =>
            new Function(
                'state',
                '$wire',
                `with (state) { return Boolean(${shown}) }`,
            ),
    )
    assert.equal(messages.length, 4)

    for (let moment = 0; moment < 32; moment++) {
        const is = (bit) => Boolean(moment & (1 << bit))
        const state = {
            saving: is(0),
            unsaved: is(1),
            timer: is(2) ? 7 : null,
            before: is(3) ? '{}' : null,
        }
        const shown = messages.filter((message) =>
            message(state, { autosavedAt: is(4) ? '2026-01-01' : null }),
        )

        assert.equal(shown.length, 1, JSON.stringify([state, is(4)]))
    }
})
