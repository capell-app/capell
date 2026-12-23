import assert from 'node:assert/strict'
import test from 'node:test'
import { startTextImages } from '../../resources/js/components/text-images.js'
import { cleanWord } from '../../resources/js/components/word-paste.js'

const item = (level, bullet, text) =>
    `<p class=MsoListParagraph style='text-indent:-.25in;mso-list:l0 level${level} lfo1'><![if !supportLists]><span style='mso-list:Ignore'>${bullet}<span>&nbsp;&nbsp; </span></span><![endif]>${text}</p>`

test('a list from Word becomes a list, with the lists inside it', () => {
    const { html } = cleanWord(
        [
            '<p class=MsoNormal>Bring:</p>',
            item(1, '·', 'Boots'),
            item(1, '·', 'Food'),
            item(2, 'o', '<b>Bread</b>'),
            item(1, '·', 'Water'),
            '<p class=MsoNormal>Then:</p>',
            item(1, '1.', 'Walk'),
            item(1, '2.', 'Rest'),
        ].join('\n'),
    )

    assert.equal(
        html.replaceAll('\n', ''),
        '<p class=MsoNormal>Bring:</p>' +
            '<ul><li><p>Boots</p></li><li><p>Food</p><ul><li><p><b>Bread</b></p></li></ul></li><li><p>Water</p></li></ul>' +
            '<p class=MsoNormal>Then:</p>' +
            '<ol><li><p>Walk</p></li><li><p>Rest</p></li></ol>',
    )
})

test('the marks round a bullet may be comments', () => {
    const { html } = cleanWord(
        item(1, '·', 'Boots')
            .replace('<![if !supportLists]>', '<!--[if !supportLists]-->')
            .replace('<![endif]>', '<!--[endif]-->'),
    )

    assert.equal(html, '<ul><li><p>Boots</p></li></ul>')
})

test("a main heading becomes the page's second heading", () => {
    const { html } = cleanWord(
        '<h1 style="mso-outline-level:1">Walks</h1><h2>North</h2><hr>',
    )

    assert.equal(
        html,
        '<h2 style="mso-outline-level:1">Walks</h2><h2>North</h2><hr>',
    )
})

test("a picture on the writer's computer is left out and counted once", () => {
    const word = cleanWord(
        `<p class=MsoNormal><!--[if gte vml 1]><v:shape><v:imagedata src="file:///C:/a.png"/></v:shape><img src="file:///C:/a.png"><![endif]--><![if !vml]><img width=20 src="file:///C:/a.png"><![endif]>Tea</p><img src="https://example.com/b.png">`,
    )

    assert.equal(word.lostPictures, 1)
    assert.ok(!word.html.includes('file:'))
    assert.ok(word.html.includes('Tea'))
    assert.ok(word.html.includes('https://example.com/b.png'))
})

test('text from anywhere else is left alone', () => {
    assert.equal(cleanWord('<h1>Walks</h1><img src="file:///a.png">'), null)
    assert.equal(cleanWord(''), null)
})

test('pasting from Word goes into the text box and says what was left behind', (t) => {
    const heard = {}
    const pasted = []
    const said = []
    const text = { contains: () => true, closest: () => null }
    const field = {
        dataset: { richEditorKey: 'content' },
        closest: () => ({ getAttribute: () => 'form' }),
    }
    const box = {
        dataset: {
            textImages: JSON.stringify({
                messages: { lostPicture: 'One.', lostPictures: ':count lost.' },
            }),
        },
        querySelector: () => field,
    }

    globalThis.window = {
        Alpine: {
            $data: () => ({
                getEditor: () => ({
                    isEditable: true,
                    view: { dom: text, pasteHTML: (html) => pasted.push(html) },
                }),
            }),
        },
        Livewire: { find: () => ({}) },
        FilamentNotification: class {
            title(words) {
                said.push(words)

                return this
            }
            danger = () => this
            duration = () => this
            send = () => {}
        },
    }
    t.after(() => delete globalThis.window)
    startTextImages({
        addEventListener: (name, listener) => (heard[name] = listener),
    })

    const paste = (html) => {
        let taken = false
        heard.paste({
            target: { closest: () => box },
            clipboardData: {
                files: [],
                getData: (type) => (type === 'text/html' ? html : 'words'),
            },
            preventDefault: () => (taken = true),
            stopPropagation: () => {},
        })

        return taken
    }
    const picture = '<img src="file:///C:/a.png">'

    assert.equal(paste('<h1>Ordinary</h1>'), false)
    assert.equal(paste('<h1 class=MsoTitle>Walks</h1>'), true)
    assert.equal(paste(`<p class=MsoNormal>${picture}</p>`), true)
    assert.equal(paste(`<p class=MsoNormal>${picture}${picture}</p>`), true)
    assert.equal(pasted[0], '<h2 class=MsoTitle>Walks</h2>')
    assert.deepEqual(said, ['One.', '2 lost.'])
})
