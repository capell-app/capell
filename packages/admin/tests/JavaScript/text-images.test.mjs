import assert from 'node:assert/strict'
import test from 'node:test'
import { megabytes } from '../../resources/js/components/fit-photo.js'
import {
    addPhotos,
    photoProblem,
    startTextImages,
    takeWords,
} from '../../resources/js/components/text-images.js'

const messages = {
    size: 'This photo is :size MB. Your site accepts photos up to 2 MB.',
    type: 'Not a photo.',
    failed: 'Try again.',
    uploading: 'Adding your photo.',
}
const photo = (size, type = 'image/jpeg') => ({ size, type })

/** A text box as plain letters, where a photo shows as #. */
function textBox(text = '') {
    const listeners = new Set()
    const editor = {
        isEditable: true,
        isDestroyed: false,
        on: (name, listener) => listeners.add(listener),
        off: (name, listener) => listeners.delete(listener),
        write(position, letters) {
            text = text.slice(0, position) + letters + text.slice(position)
            const map = (place, side) =>
                place > position || (place === position && side > 0)
                    ? place + letters.length
                    : place
            listeners.forEach((listener) =>
                listener({ transaction: { mapping: { map } } }),
            )
        },
        commands: {
            insertContentAt: (position, photos) =>
                editor.write(position, '#'.repeat(photos.length)),
        },
        text: () => text,
        listeners,
    }

    return editor
}

function settings() {
    const said = []

    return {
        said,
        types: ['image/jpeg'],
        maxBytes: 2 * 1024 * 1024,
        messages,
        refuse: (problem) => said.push(problem),
        tellBox: (name) => said.push(name),
        tellForm: (name) => said.push(name),
    }
}

function upload() {
    let finish
    const promise = new Promise((resolve, reject) => {
        finish = { resolve, reject }
    })

    return { send: () => promise, ...finish }
}

test('a photo that is too big is refused with its size and the limit, and is not sent', async () => {
    const editor = textBox('Hello')
    const box = settings()

    await addPhotos(editor, [photo(10_600_000)], 5, box, () =>
        assert.fail('A photo that is too big must not be sent.'),
    )

    assert.deepEqual(box.said, [
        'form-processing-started',
        'form-processing-finished',
        'This photo is 10.6 MB. Your site accepts photos up to 2 MB.',
    ])
    assert.equal(editor.text(), 'Hello')
    assert.equal(editor.listeners.size, 0)
})

test('a photo that is too big is made smaller first, and lands where it was put however much is typed meanwhile', async () => {
    const editor = textBox('Hello')
    const box = settings()
    const smaller = photo(1_500_000)
    const sent = []
    let fitted
    const added = addPhotos(
        editor,
        [photo(10_600_000)],
        5,
        box,
        async (file) => sent.push(file) && { type: 'image' },
        () => new Promise((resolve) => (fitted = resolve)),
    )

    // Saving waits already, and writing goes on.
    assert.deepEqual(box.said, ['form-processing-started'])
    editor.write(0, 'Hi! ')
    fitted([smaller])
    await added

    assert.deepEqual(sent, [smaller])
    assert.equal(editor.text(), 'Hi! Hello#')
    assert.equal(box.said.at(-2), 'form-processing-finished')
})

test('a photo just over the limit does not read as the same size as the limit', () => {
    assert.equal(megabytes(2 * 1024 * 1024 + 1), '2.1')
    assert.equal(photoProblem([photo(2 * 1024 * 1024)], settings()), null)
    assert.equal(
        photoProblem([photo(10, 'text/plain')], settings()),
        'Not a photo.',
    )
})

test('letters typed while a photo is sent are kept, and the photo lands where it was put', async () => {
    const editor = textBox('Hello')
    const box = settings()
    const sent = upload()
    const added = addPhotos(editor, [photo(1000)], 5, box, sent.send)

    assert.equal(editor.isEditable, true)
    editor.write(5, ' and welcome')
    editor.write(0, 'Hi! ')
    sent.resolve({ type: 'image' })
    await added

    assert.equal(editor.text(), 'Hi! Hello# and welcome')
    assert.equal(editor.listeners.size, 0)
    assert.deepEqual(box.said, [
        'form-processing-started',
        'rich-editor-uploading-file',
        'form-processing-finished',
        'rich-editor-uploaded-file',
    ])
})

test('a photo the server turns away is mentioned, and the letters stay', async () => {
    const editor = textBox('Hello')
    const box = settings()
    const sent = upload()
    const added = addPhotos(editor, [photo(1000)], 5, box, sent.send)

    editor.write(5, '!')
    sent.reject(new Error('refused'))
    await added

    assert.equal(editor.text(), 'Hello!')
    assert.equal(box.said.at(-1), 'Try again.')
    assert.ok(box.said.includes('form-processing-finished'))
})

test('a photo that the page gave up is mentioned once', async () => {
    // Bug caught: the page said that the file was not uploaded, and the text box said it once more.
    const givenUp = (said) =>
        Object.assign(new Event('capell-upload-given-up'), { detail: { said } })
    const editor = textBox('Hello')
    const box = { ...settings(), form: new EventTarget() }
    const sent = upload()
    const added = addPhotos(editor, [photo(1000)], 5, box, sent.send)

    box.form.dispatchEvent(givenUp(true))
    sent.reject(new Error('stopped'))
    await added

    assert.ok(!box.said.includes('Try again.'))
    assert.equal(box.said.at(-1), 'rich-editor-uploaded-file')

    // On a screen where the page has nothing to say it with, the text box still says it.
    const next = upload()
    const again = addPhotos(editor, [photo(1000)], 5, box, next.send)

    box.form.dispatchEvent(givenUp(false))
    next.reject(new Error('stopped'))
    await again

    assert.equal(box.said.at(-1), 'Try again.')
})

test('a text box closed while a photo is sent lets its form go again', async () => {
    const editor = textBox('Hello')
    const box = settings()
    const sent = upload()
    const added = addPhotos(editor, [photo(1000)], 5, box, sent.send)

    editor.isDestroyed = true
    sent.resolve({ type: 'image' })
    await added

    assert.equal(editor.text(), 'Hello')
    assert.equal(box.said.at(-1), 'form-processing-finished')
})

test('text copied with a picture, and anything outside a text box, is left alone', () => {
    const heard = {}
    startTextImages({
        addEventListener: (name, listener, early) => {
            assert.equal(early, true)
            heard[name] = listener
        },
    })
    const event = (files, text = '') => ({
        target: { closest: () => null },
        clipboardData: { files, getData: () => text },
        dataTransfer: { files },
        preventDefault: () => assert.fail('The event was taken.'),
        stopPropagation: () => assert.fail('The event was taken.'),
    })

    heard.paste(event([photo(1000)], 'words'))
    heard.paste(event([photo(1000)]))
    heard.paste(event([]))
    heard.drop({ ...event([photo(1000)]), type: 'drop' })
})

test('gives the text box words from a word processor tidied, and says which pictures stayed behind', (t) => {
    const done = []
    const editor = {
        isEditable: true,
        view: {
            dom: { contains: () => true, closest: () => null },
            pasteHTML: (html) => done.push(html),
        },
    }
    const field = {
        dataset: { richEditorKey: 'content' },
        closest: () => ({ getAttribute: () => 'wire' }),
    }
    const box = {
        dataset: {
            textImages: JSON.stringify({ messages: { lost: 'Lost: :count.' } }),
        },
        querySelector: () => field,
    }
    const browser = {
        window: {
            Alpine: { $data: () => ({ getEditor: () => editor }) },
            Livewire: { find: () => ({}) },
            FilamentNotification: class {
                title(words) {
                    done.push(words)

                    return this
                }
                danger() {
                    return this
                }
                duration() {
                    return this
                }
                send() {}
            },
        },
    }
    const before = Object.keys(browser).map((name) => [name, globalThis[name]])
    Object.assign(globalThis, browser)
    t.after(() => Object.assign(globalThis, Object.fromEntries(before)))

    const event = {
        target: {
            closest: () => box,
            // Firefox empties a paste event that a script makes.
            dispatchEvent: () => done.push('an event'),
        },
        clipboardData: { getData: () => 'Trip' },
        preventDefault: () => done.push('taken'),
        stopPropagation: () => {},
    }

    takeWords(event, '<h1>Trip</h1><img src="file:///C:/a.png">')
    assert.deepEqual(done.splice(0), ['taken', '<h2>Trip</h2>', 'Lost: 1.'])

    takeWords(event, '<p>Plain words</p>')
    assert.deepEqual(done, [])
})
