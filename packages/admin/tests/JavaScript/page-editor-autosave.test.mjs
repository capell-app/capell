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
const editor = (t, { framed = false, form = { text: 'Published' } } = {}) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })

    const listeners = {}
    const page = {
        addEventListener: (name, listener) => (listeners[name] = listener),
        querySelector: () => (framed ? {} : null),
        visibilityState: 'visible',
    }
    const watchers = {}
    const closed = []
    let answered, sent, finished
    const left = []
    globalThis.window = {
        addEventListener: (name, listener) => (listeners[name] = listener),
        removeEventListener() {},
        capellKeepWordsOnLeave: (wire, method) => left.push(method),
        dispatchEvent: (event) => {
            assert.equal(event.type, 'close-notification')
            closed.push(event.detail.id)
        },
        Livewire: {
            interceptMessage(callback) {
                callback({
                    message: { component: { id: 'editor' } },
                    onSend: (listener) => (sent = listener),
                    onSuccess: (listener) => (answered = listener),
                    onFinish: (listener) => (finished = listener),
                })

                return () => (answered = null)
            },
        },
    }
    const $wire = {
        id: 'editor',
        data: structuredClone(form),
        autosavedAt: null,
        isFormKept: true,
        saves: 0,
        __instance: { canonical: { data: structuredClone(form) } },
        autosave() {
            this.saves++

            return Promise.resolve()
        },
        $watch: (name, callback) => (watchers[name] = callback),
    }
    const state = new Function('$wire', `return (${attribute('x-data')})`)(
        $wire,
    )
    state.$dispatch = () => {}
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

    // What the server has stored or kept, and what it says of its own form in every answer.
    let kept = JSON.stringify(form)
    const holds = (data) => {
        $wire.__instance.canonical.data = data
        $wire.isFormKept = JSON.stringify(data) === kept
    }

    return {
        leave: () => {
            listeners.pagehide()

            return left
        },
        $wire,
        state,
        closed,
        send: () => sent(),
        finish: () => {
            answered({ onRender: (callback) => callback() })
            finished()
        },
        /** The request never comes back, for example because the connection is gone. */
        fail: () => finished(),
        answer: () => answered?.({ onRender: (callback) => callback() }),
        published(words, id) {
            const earlier = $wire.publishedMessageId ?? null
            kept = JSON.stringify(words)
            holds(words)
            $wire.publishedMessageId = id
            watchers.publishedMessageId(id, earlier)
            run(attribute('x-on:page-editor-saved.window'))
            run(attribute('x-on:page-editor-save-acknowledged.window'))
        },
        /** Only the dates changed: the page is said to be saved, and its form was not. */
        datesChanged: () => run(attribute('x-on:page-editor-saved.window')),
        /** The server answers with a form it changed itself, such as a picture that a button took out. */
        changedByServer(data) {
            sent()
            holds(data)
            $wire.data = structuredClone(data)
            watchers.data()
            answered({ onRender() {} })
            finished()
        },
        /** The server got the form as it is here, and could not keep it. */
        refusedByServer(data) {
            sent()
            holds(data)
            answered({ onRender() {} })
            finished()
        },
        /** The server kept the form as it was sent, together with something else. */
        keptByServer(data) {
            sent()
            kept = JSON.stringify(data)
            holds(data)
            // It counts in seconds, so two answers can bear the same time.
            $wire.autosavedAt = '2026-12-27T03:00:00+00:00'
            answered({ onRender() {} })
            finished()
        },
        set(data) {
            $wire.data = data
            watchers.data()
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
            listeners[name]?.({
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
        page.wait()
    }

    assert.equal(page.$wire.saves, 0)
})

test('a picture chosen in a dialog is kept once it is in the form', (t) => {
    const page = editor(t)
    page.fire('click', '.fi-modal')
    page.changedByServer({ text: 'Published', image: 'harbour.jpg' })
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('another choice, a removed tag and a removed picture are kept without any typing', (t) => {
    const form = { text: 'Published', author: 1, tags: ['a', 'b'], image: 'a' }

    for (const [name, change] of Object.entries({
        'another choice': { author: 2 },
        'a removed tag': { tags: ['a'] },
        'the last tag removed': { tags: [] },
        'a cleared choice': { author: null },
    })) {
        const page = editor(t, { form })
        page.set({ ...form, ...change })
        assert.equal(page.state.isNewer, true, name)
        page.wait()
        assert.equal(page.$wire.saves, 1, name)
        t.mock.timers.reset()
    }

    const page = editor(t, { form })
    page.changedByServer({ ...form, image: null })
    assert.equal(page.state.isNewer, true)
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('a change that is taken back before it was kept leaves nothing to keep or preview', (t) => {
    const page = editor(t, { form: { tags: ['a'] } })
    page.set({ tags: [] })
    page.set({ tags: ['a'] })
    assert.equal(page.state.isNewer, false)
    page.wait()
    assert.equal(page.$wire.saves, 0)
})

test('what the server kept already is not sent again', (t) => {
    const page = editor(t, { form: { parent: 1 } })
    page.set({ parent: 2 })
    page.keptByServer({ parent: 2 })
    page.wait()
    assert.equal(page.$wire.saves, 0)

    page.set({ parent: 1 })
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

for (const [name, change] of Object.entries({
    'taken away': ({ a }) => ({ a }),
    moved: ({ a, b }) => ({ b, a }),
    added: ({ a, b }) => ({ a, b, c: { type: 'text' } }),
})) {
    test(`a block ${name} with a button is kept too, once words were kept before it`, (t) => {
        const blocks = { a: { type: 'text' }, b: { type: 'text', data: {} } }
        const page = editor(t, { form: { text: 'Published', blocks } })
        page.$wire.data = { text: 'Typed', blocks }
        page.fire('input')
        page.wait()
        page.keptByServer({ text: 'Typed', blocks })
        assert.equal(page.$wire.saves, 1)

        const changed = { text: 'Typed', blocks: change(blocks) }
        page.changedByServer(changed)
        assert.equal(page.state.isNewer, true)
        page.wait()
        assert.equal(page.$wire.saves, 2)

        page.keptByServer(changed)
        page.wait()
        assert.equal(page.$wire.saves, 2)
    })
}

test('what a button changed is kept after a save that was undone', (t) => {
    const page = editor(t, { form: { tags: ['a'] } })
    page.changedByServer({ tags: [] })
    page.send()
    page.state.forgetChange()
    // The answer changes nothing in the form and says that it is stored nowhere.
    page.finish()
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('a change whose autosave got lost on its way is kept with the next answer', (t) => {
    const page = editor(t, { form: { tags: ['a'] } })
    page.set({ tags: [] })
    page.wait()
    page.send()
    page.fail()
    page.wait()
    assert.equal(page.$wire.saves, 1)

    page.send()
    page.finish()
    page.wait()
    assert.equal(page.$wire.saves, 2)
})

test('a form the server does not keep is not sent over and over', (t) => {
    const page = editor(t, { form: { tags: ['a'] } })
    page.set({ tags: [] })
    page.wait()
    assert.equal(page.$wire.saves, 1)
    page.refusedByServer({ tags: [] })
    page.wait()
    page.wait()
    assert.equal(page.$wire.saves, 1)

    // The next change is, and so is the same one after a colleague lets go of the page.
    page.set({ tags: ['b'] })
    page.wait()
    assert.equal(page.$wire.saves, 2)
    page.state.unsaved = true
    page.free()
    assert.equal(page.$wire.saves, 3)
})

test('a change taken back while it was saved is kept', (t) => {
    const page = editor(t, { form: { tags: ['a'] } })
    page.set({ tags: [] })
    page.send()
    page.set({ tags: ['a'] })
    page.published({ tags: [] }, 'first')
    page.finish()
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('a change that was saved before it was kept does not become a draft', (t) => {
    const page = editor(t, { form: { tags: ['a'] } })
    page.set({ tags: [] })
    page.published({ tags: [] }, 'first')
    assert.equal(page.state.isNewer, false)
    page.wait()
    assert.equal(page.$wire.saves, 0)
})

test('a save that takes long does not leave what it saved as a draft', (t) => {
    const page = editor(t, { form: { tags: ['a'] } })
    page.set({ tags: [] })
    page.send()
    page.wait()
    page.wait()
    assert.equal(page.$wire.saves, 0)

    page.published({ tags: [] }, 'first')
    page.finish()
    page.wait()
    assert.equal(page.$wire.saves, 0)

    // Changed while it was saved: that is kept once the answer is there.
    page.send()
    page.set({ tags: ['b'] })
    page.published({ tags: [] }, 'second')
    page.wait()
    page.finish()
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('new dates do not make an unsaved change look saved', (t) => {
    const page = editor(t, { form: { image: 'a' } })
    page.changedByServer({ image: null })
    page.datesChanged()
    assert.equal(page.state.isNewer, true)
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('an open tab, a picture box that is open and empty settings are no change', (t) => {
    const text = (attrs, content = []) => ({
        type: 'doc',
        content: [{ type: 'image', attrs }, ...content],
    })
    const form = { activeTab: 1, content: text({ src: 'a', id: 'b' }) }
    const page = editor(t, { form })
    page.set({
        activeTab: 2,
        image_source_choosing: true,
        content: text({ id: 'b', src: 'a', width: null }),
    })
    assert.equal(page.state.isNewer, false)
    page.wait()
    assert.equal(page.$wire.saves, 0)
})

test('blocks in another order are a change', (t) => {
    const [a, b] = [
        { type: 'text', data: { text: 'A' } },
        { type: 'text', data: { text: 'B' } },
    ]
    const page = editor(t, { form: { blocks: { a, b } } })
    page.set({ blocks: { b, a } })
    page.wait()
    assert.equal(page.$wire.saves, 1)
})

test('pictures in another order are a change', (t) => {
    const [a, b] = [
        '0b6f6a52-4f0e-4a53-9d0f-3f1f5f3c1a01',
        'f3c1a010-4f0e-4a53-9d0f-0b6f6a523f1f',
    ]
    const page = editor(t, {
        form: { gallery: { [a]: 'a.jpg', [b]: 'b.jpg' } },
    })
    page.set({ gallery: { [b]: 'b.jpg', [a]: 'a.jpg' } })
    page.wait()
    assert.equal(page.$wire.saves, 1)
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

test('the badge says where the page stands and never that something is being saved', () => {
    const badge = view.slice(
        view.indexOf('<x-filament::badge'),
        view.indexOf('</x-filament::badge>'),
    )

    assert.match(badge, /\$standing->getLabel\(\)/)
    assert.doesNotMatch(badge, /x-show|x-text|x-bind/)
})

test('Preview shows as soon as something is typed, and keeps its place otherwise', (t) => {
    const page = editor(t)
    // The page has nothing to preview when it opens.
    const classes = attribute('x-bind:class').replace(
        '@js($hasPreview)',
        'false',
    )
    const isInvisible = () =>
        new Function('state', '$wire', `with (state) { return (${classes}) }`)(
            page.state,
            page.$wire,
        ).invisible

    assert.equal(isInvisible(), true)

    page.change('Something typed')
    page.fire('input')
    assert.equal(isInvisible(), false)
})

test('a tab that closes sends what was typed in its last seconds, and nothing that is kept', async (t) => {
    const page = editor(t)
    assert.deepEqual(page.leave(), [])
    page.fire('input')
    assert.deepEqual(page.leave(), ['autosave'])
    page.wait()
    await Promise.resolve()
    await Promise.resolve()
    assert.deepEqual(page.leave(), ['autosave'])
})
