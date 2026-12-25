import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const source = await readFile(
    new URL(
        '../../src/Filament/Components/Forms/Page/TextBoxesFold.php',
        import.meta.url,
    ),
    'utf8',
)

/** The JavaScript one constant of the class holds, as the page gets it. */
function script(constant) {
    const found = source.match(
        new RegExp(`const string ${constant} = <<<'JS'\\n([\\s\\S]*?)\\n\\s*JS;`),
    )
    assert.ok(found, `TextBoxesFold holds the script ${constant}`)

    return found[1]
}

// Node before 19 has no CustomEvent of its own.
globalThis.CustomEvent ??= class {
    constructor(type) {
        this.type = type
    }
}

const emptyBox = {
    type: 'doc',
    content: [{ type: 'paragraph', attrs: { textAlign: 'start' } }],
}

test('no script of the text boxes holds a double quote, which would end its attribute', () => {
    assert.equal(script('HOLDS_WORDS').includes('"'), false)
    assert.equal(script('OPEN_ON_WORDS').includes('"'), false)
})

test('tells an empty text box from one that holds something, as the server does', () => {
    const holdsWords = new Function(
        `${script('HOLDS_WORDS')}; return holdsWords`,
    )()

    for (const empty of [
        null,
        undefined,
        '',
        '<p></p>',
        '<p>&nbsp;<br></p>\n<p> \u200B</p>',
        [],
        {},
        emptyBox,
        {
            type: 'doc',
            content: [{ type: 'paragraph', content: [{ type: 'hardBreak' }] }],
        },
    ]) {
        assert.equal(holdsWords(empty), false, JSON.stringify(empty))
    }

    for (const words of [
        '<p>Open on Sundays</p>',
        '<p>0</p>',
        '<p><img src="/van.jpg"></p>',
        {
            type: 'doc',
            content: [
                {
                    type: 'paragraph',
                    content: [{ type: 'text', text: 'Hello' }],
                },
            ],
        },
        { type: 'doc', content: [{ type: 'image', attrs: { src: '/van.jpg' } }] },
        { a1: { type: 'paragraph', data: { text: 'Hello' } } },
    ]) {
        assert.equal(holdsWords(words), true, JSON.stringify(words))
    }
})

test('asks the section inside the wrapper to open, and only when words arrive', () => {
    const watchers = {}
    const events = []
    const section = { dispatchEvent: (event) => events.push(event.type) }
    const wrapper = {
        querySelector: (selector) => (selector === 'section' ? section : null),
    }
    const wire = {
        $watch: (path, callback) => {
            watchers[path] = callback
        },
    }
    const opener = script('OPEN_ON_WORDS')
        .replace('__HOLDS_WORDS__', script('HOLDS_WORDS'))
        .replace('__PATHS__', "'data.content', 'data.meta.hero'")

    new Function('$el', '$wire', `return ${opener}`)(wrapper, wire)

    assert.deepEqual(Object.keys(watchers), ['data.content', 'data.meta.hero'])

    // The server sends the same empty box back after every save: nothing opens.
    watchers['data.content'](emptyBox)
    watchers['data.meta.hero'](null)
    assert.deepEqual(events, [])

    // An earlier version is restored and brings words with it.
    watchers['data.meta.hero']('<p>Vans for hire</p>')
    assert.deepEqual(events, ['expand'])
})
