import assert from 'node:assert/strict'
import test from 'node:test'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'

const published = readFileSync(
    new URL(
        '../../publishes/build/js/filament/keep-newer-state.js',
        import.meta.url,
    ),
    'utf8',
)

/** The page editor as the published script meets it: a form with a photo box, and Publish in the header outside it. */
function pageEditor({
    stored = null,
    allowMultiple = false,
    isSlow = false,
} = {}) {
    const heard = {}
    const looks = []
    const alarm = { rings: null, set: 0 }
    const cancelled = []
    const asked = []
    const formHeard = {}
    const said = []
    const pondHeard = {}
    const attributes = new Set()
    const waiting = {
        'data-capell-waits-for-uploads': 'Still uploading',
        'data-capell-upload-failed': 'Not uploaded',
    }
    const publish = {
        closest: () => publish,
        getAttribute: (name) => waiting[name],
    }
    const form = {
        isConnected: true,
        closest: () => null,
        addEventListener: (name, answer) => (formHeard[name] = answer),
        querySelectorAll: () => [file],
        dispatchEvent: ({ type }) => formHeard[type]?.(),
    }
    const file = { closest: (query) => (query === 'form' ? form : file) }
    const sent = {
        status: 2,
        abortProcessing: () => {
            sent.status = 2
            // FilePond tells it a moment later.
            stopped.push(() => page.stop())
        },
    }
    const stopped = []
    const box = {
        state: stored ? { ...stored } : {},
        pond: {
            allowMultiple,
            on: (name, answer) => (pondHeard[name] = answer),
            getFiles: () => [sent],
        },
    }

    class FilamentNotification {
        title(words) {
            this.words = words
            return this
        }
        info() {
            return this
        }
        danger() {
            return this
        }
        send() {
            said.push(this.words)
        }
    }
    class FormData {}
    class XMLHttpRequest {
        upload = {
            addEventListener: (name, answer) => (this[name] = answer),
        }
        addEventListener(name, answer) {
            this[name] = answer
        }
        send() {}
    }
    const window = {
        FilamentNotification,
        FormData,
        Blob: class {},
        XMLHttpRequest,
        Alpine: { $data: () => box },
        Livewire: { interceptMessage: (listener) => asked.push(listener) },
    }

    vm.runInNewContext(published, {
        window,
        // A slow server: each look at the form waits until the test lets it happen.
        setTimeout: (callback, delay) => {
            if (delay === 60000) {
                alarm.set++

                return (alarm.rings = callback)
            }

            return isSlow ? looks.push(callback) : callback()
        },
        clearTimeout: () => (alarm.rings = null),
        CustomEvent: class {
            constructor(type) {
                this.type = type
            }
        },
        document: {
            addEventListener: (name, answer) => (heard[name] = answer),
            querySelector: () => publish,
            querySelectorAll: () => [file],
            documentElement: {
                toggleAttribute: (name, on) =>
                    on ? attributes.add(name) : attributes.delete(name),
            },
        },
    })

    const page = {
        box,
        form,
        said,
        cancelled,
        looksHeld: () => attributes.has('data-capell-uploading'),
        choose(name, how = 'change') {
            heard[how]({ target: file, clipboardData: { files: [name] } })
            // Filament takes the stored file out first. A slow server has not answered yet.
            if (!isSlow) box.state = {}
            pondHeard.processfilestart?.()
            this.chosen = name
        },
        start() {
            sent.status = 3
            heard['form-processing-started']({ target: form })
        },
        /** A request of the component that has no answer yet. */
        ask(name, ...params) {
            const request = {
                actions: new Set([{ name, params }]),
                component: {
                    $wire: { cancelUpload: (upload) => cancelled.push(upload) },
                },
                cancel() {
                    this.isCancelled = true
                    this.finish()
                },
            }

            for (const listener of asked)
                listener({
                    message: request,
                    onFinish: (answer) => (request.finish = answer),
                    onSuccess() {},
                })

            return request
        },
        /** Sends the file itself, and returns the request, whose progress can then be told. */
        send() {
            const request = new XMLHttpRequest()
            request.send(new FormData())

            return request
        },
        /** The minute has passed. */
        isCounting: () => alarm.rings !== null,
        /** How often the minute has started anew. */
        count: () => alarm.set,
        minute() {
            alarm.rings()
            stopped.splice(0).forEach((tell) => tell())
        },
        arrive() {
            box.state = { two: this.chosen }
            formHeard['form-processing-finished']()
        },
        fail() {
            pondHeard.error()
            formHeard['form-processing-finished']?.()
        },
        stop() {
            pondHeard.processfileabort?.()
            formHeard['form-processing-finished']?.()
        },
        wait(times) {
            for (let time = 0; time < times; time++) looks.shift()?.()
        },
        /** Whether the press reached the button. */
        press() {
            let isHeld = false
            heard.click({
                target: publish,
                preventDefault() {},
                stopImmediatePropagation: () => (isHeld = true),
            })
            return !isHeld
        },
    }

    return page
}

test('Publish waits for a photo that is still uploading, says so, and works once it has arrived', () => {
    const page = pageEditor()
    assert.equal(page.press(), true)

    page.choose('new.jpg')
    page.start()
    assert.equal(page.looksHeld(), true)
    assert.equal(page.press(), false)
    assert.deepEqual(page.said, ['Still uploading'])

    page.arrive()
    assert.equal(page.looksHeld(), false)
    assert.equal(page.press(), true)
    assert.deepEqual(page.box.state, { two: 'new.jpg' })
})

test('a photo that does not arrive is mentioned, and the one that was there stays', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg')
    page.start()
    page.fail()

    assert.deepEqual(page.said, ['Not uploaded'])
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)

    // "Try again" sends the same file once more, and it takes the place of the old one.
    page.choose('new.jpg')
    page.start()
    page.arrive()
    assert.deepEqual(page.box.state, { two: 'new.jpg' })
})

test('a form that was closed during an upload holds nothing back', () => {
    const page = pageEditor()
    page.choose('new.jpg')
    page.start()
    page.form.isConnected = false

    assert.equal(page.press(), true)
})

test('an upload that is stopped half-way leaves the photo that was there', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg')
    page.start()
    page.stop()

    assert.deepEqual(page.said, [])
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('the photo that was there comes back when the server is slow to take it out of the form', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' }, isSlow: true })
    page.choose('too-large.jpg')
    page.fail()

    // Five seconds on, the server has still not answered: the buttons go on waiting.
    page.wait(100)
    assert.equal(page.press(), false)

    page.box.state = {}
    page.wait(1)
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('a pasted photo that does not arrive leaves the photo that was there', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg', 'paste')
    page.start()
    page.fail()

    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
})

test('a photo without any progress for a minute is given up, and the one that was there stays', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg')
    page.start()
    assert.equal(page.press(), false)

    page.minute()
    assert.deepEqual(page.said, ['Still uploading', 'Not uploaded'])
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.looksHeld(), false)
    assert.equal(page.press(), true)
    assert.equal(page.isCounting(), false)

    // "Try again" sends it once more, in the place of the one that was put back.
    page.choose('new.jpg')
    page.start()
    page.arrive()
    assert.deepEqual({ ...page.box.state }, { two: 'new.jpg' })
})

test('a picture in a text box that never arrives is stopped, so the box and the buttons work again', () => {
    const page = pageEditor()
    page.start()
    const request = page.ask('_startUpload', 'attachments.text.one', [])

    page.minute()
    assert.deepEqual(page.cancelled, ['attachments.text.one'])
    // Livewire holds the next save until this one is answered.
    assert.equal(request.isCancelled, true)
    assert.deepEqual(page.said, ['Not uploaded'])
    assert.equal(page.press(), true)
})

test('a stored photo stays when the request that takes it out of the form is never answered', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' }, isSlow: true })
    page.choose('new.jpg')
    page.start()
    const removal = page.ask(
        'callSchemaComponentMethod',
        'form.photo',
        'deleteUploadedFile',
    )

    page.minute()
    assert.equal(removal.isCancelled, true)
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('a slow upload goes on for as long as it moves, and other requests are left alone', () => {
    const page = pageEditor()
    page.start()
    page.ask('_startUpload', 'photo.one', []).finish()
    const save = page.ask('autosave')

    const file = page.send()
    const counts = [page.count()]
    file.progress()
    counts.push(page.count())
    file.loadend()
    counts.push(page.count())
    assert.equal(new Set(counts).size, 3)

    page.ask('_finishUpload', 'photo.one', []).finish()
    page.arrive()
    assert.equal(page.isCounting(), false)
    assert.equal(save.isCancelled, undefined)

    // What has arrived is not stopped later, together with another one.
    page.start()
    page.minute()
    assert.deepEqual(page.cancelled, [])
})
