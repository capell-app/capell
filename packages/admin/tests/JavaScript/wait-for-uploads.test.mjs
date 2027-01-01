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
    const alarm = { rings: null, set: 0, left: 0 }
    const cancelled = []
    const stuck = []
    const problems = []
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
        Livewire: { interceptAction: (listener) => asked.push(listener) },
    }

    vm.runInNewContext(published, {
        window,
        console: { error: (problem) => problems.push(problem) },
        // A slow server: each look at the form waits until the test lets it happen.
        setTimeout: (callback, delay) => {
            if (delay >= 60000) {
                alarm.set++
                alarm.left = delay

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
        stuck,
        problems,
        looksHeld: () => attributes.has('data-capell-uploading'),
        choose(name, how = 'change') {
            heard[how]({ target: file, clipboardData: { files: [name] } })
            // Filament takes the stored file out first. A slow server has not answered yet.
            if (!isSlow) box.state = {}
            pondHeard.processfilestart?.()
            this.chosen = name
        },
        /** A file is chosen that the box never begins to send. */
        pick: () => heard.change({ target: file }),
        start() {
            sent.status = 3
            heard['form-processing-started']({ target: form })
        },
        /**
         * A call of the component that has no answer yet. A queued one waits behind another request of the page. One
         * behind another call gets its turn when that call ends.
         */
        ask(name, params = [], { isQueued = false, behind = null } = {}) {
            const call = {
                name,
                params,
                component: {
                    $wire: { cancelUpload: (upload) => cancelled.push(upload) },
                },
                message: null,
                isSent: false,
                hasLeft: false,
                isCancelled: false,
                // Livewire puts a call whose turn has come into a message, also when it was cancelled.
                fire() {
                    call.isSent = true
                    call.message = {
                        cancel() {
                            // Livewire takes a message that is cancelled before it has left for an open one, for good.
                            if (!call.hasLeft) stuck.push(name)

                            call.isCancelled = true
                            call.finish()
                        },
                    }
                },
                /** The message leaves, a moment after the call's turn came. */
                leave() {
                    call.hasLeft = true
                    call.tellLeft?.()
                },
                cancel() {
                    call.isCancelled = true
                    call.finish()
                },
            }

            for (const listener of asked)
                listener({
                    action: call,
                    onFinish: (answer) => (call.finish = answer),
                    onSend: (answer) => (call.tellLeft = answer),
                })

            if (behind) {
                const end = behind.finish

                behind.finish = () => {
                    end()
                    call.fire()
                }
            } else if (!isQueued) {
                call.fire()
                call.leave()
            }

            return call
        },
        /** Filament asks for the stored photo to be taken out of the form. */
        takeOut: (fileKey, options) =>
            page.ask(
                'callSchemaComponentMethod',
                ['form.photo', 'deleteUploadedFile', { fileKey }],
                options,
            ),
        /** A form that waits with a button of its own says that its stored files stay. */
        keepStoredFiles: (files) =>
            heard['capell-keep-stored-files']?.({ detail: { files } }),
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
            alarm.left -= 60000

            if (alarm.left > 0) return

            alarm.rings()
            stopped.splice(0).forEach((tell) => tell())
        },
        arrive() {
            sent.status = 5
            box.state = { two: this.chosen }
            formHeard['form-processing-finished']()
        },
        /** The box has its file, and its form has not heard so yet. */
        finishQuietly(state) {
            sent.status = 5
            box.state = state
        },
        /** The box refuses the file itself, and has told the person why. */
        refuse() {
            sent.status = 8
            pondHeard.error({ main: 'Too large', isSaid: true })
        },
        /** A photo is made smaller before it is sent. */
        fit() {
            let finish
            const until = new Promise((resolve) => (finish = resolve))
            heard['capell-photo-fitting']({ target: form, detail: { until } })

            return async () => {
                finish()
                await until
            }
        },
        fail() {
            sent.status = 6
            pondHeard.error()
            formHeard['form-processing-finished']?.()
        },
        stop() {
            sent.status = 2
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

test('Publish waits while a photo is made smaller', async () => {
    const page = pageEditor()
    const finish = page.fit()

    assert.equal(page.press(), false)
    await finish()
    assert.equal(page.press(), true)
})

test('a picture that was refused for its size is not mentioned twice, and the one that was there stays', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.gif')
    page.box.state = {}
    page.refuse()

    assert.deepEqual(page.said, [])
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('two pictures refused one after the other leave Publish free, for nothing takes the stored one out', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' }, isSlow: true })

    for (let time = 0; time < 2; time++) {
        page.pick()
        page.refuse()
        assert.equal(page.press(), false)
        page.wait(20)
        assert.equal(page.press(), true)
    }

    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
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
    const request = page.ask('_startUpload', ['attachments.text.one', []])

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
    const removal = page.takeOut('one')

    page.minute()
    assert.equal(removal.isCancelled, true)
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('a slow upload goes on for as long as it moves, and other requests are left alone', () => {
    const page = pageEditor()
    page.start()
    page.ask('_startUpload', ['photo.one', []]).finish()
    const save = page.ask('autosave')

    const file = page.send()
    const counts = [page.count()]
    file.progress()
    counts.push(page.count())
    file.loadend()
    counts.push(page.count())
    assert.equal(new Set(counts).size, 3)

    page.ask('_finishUpload', ['photo.one', []]).finish()
    page.arrive()
    assert.equal(page.isCounting(), false)
    assert.equal(save.isCancelled, false)

    // What has arrived is not stopped later, together with another one.
    page.start()
    page.minute()
    assert.deepEqual(page.cancelled, [])
})

test('a server that has the whole file gets five minutes to answer', () => {
    // Bug caught: a file that had left was given up after a minute, and each new try ended the same way.
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg')
    page.start()
    page.ask('_startUpload', ['photo.one', []]).finish()
    const file = page.send()
    file.progress()
    file.load()

    for (let minute = 0; minute < 4; minute++) page.minute()
    assert.deepEqual(page.cancelled, [])
    assert.equal(page.press(), false)

    // A sign of another upload does not make that wait shorter.
    page.ask('_startUpload', ['text.two', []])
    for (let minute = 0; minute < 4; minute++) page.minute()
    assert.deepEqual(page.cancelled, [])

    // The answer to the file is followed by a call that says it is there.
    file.loadend()
    const finish = page.ask('_finishUpload', ['photo.one', []])
    for (let minute = 0; minute < 4; minute++) page.minute()
    assert.equal(finish.isCancelled, false)

    page.minute()
    assert.equal(finish.isCancelled, true)
    assert.deepEqual(page.cancelled, ['photo.one', 'text.two'])
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('a file that is still being handed over is given up after a minute without progress', () => {
    const page = pageEditor()
    page.start()
    page.ask('_startUpload', ['photo.one', []]).finish()
    page.send().progress()

    page.minute()
    assert.deepEqual(page.cancelled, ['photo.one'])
    assert.equal(page.press(), true)
})

for (const isQueued of [false, true])
    test(`the stored photo stays when the request that takes it out is ${isQueued ? 'waiting for its turn' : 'open'} after half a minute`, () => {
        // Bug caught: the buttons worked again, and the late answer took the photo out just before the page was saved.
        const page = pageEditor({ stored: { one: 'old.jpg' }, isSlow: true })
        page.choose('too-large.jpg')
        const removal = page.takeOut('one', { isQueued })
        const other = page.takeOut('of another box')
        page.fail()

        page.wait(599)
        assert.equal(removal.isCancelled, false)
        assert.equal(page.press(), false)

        page.wait(1)
        assert.equal(page.press(), true)
        assert.equal(removal.isCancelled, true)
        assert.equal(other.isCancelled, false)
        assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })

        // Its turn comes after all: it must not leave.
        removal.isSent = false
        removal.fire()
        assert.equal(removal.isSent, false)
    })

test('a form with a button of its own can keep its stored photo from a late answer', () => {
    // Bug caught: only the page's own buttons had this. A panel's Save worked again after half a minute, and the late
    // answer took the photo out just before the save.
    const page = pageEditor({ stored: { one: 'old.jpg' }, isSlow: true })
    const removal = page.takeOut('one')
    const other = page.takeOut('of another box')
    const start = page.ask('_startUpload', ['text.two', []])

    page.keepStoredFiles({ one: 'old.jpg' })
    assert.equal(removal.isCancelled, true)
    assert.equal(other.isCancelled, false)
    assert.equal(start.isCancelled, false)
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })

    // Bug caught: anything but a list of files threw an error in the page, as the event is open to every package.
    assert.doesNotThrow(() => page.keepStoredFiles('one'))
    assert.equal(other.isCancelled, false)
})

test('a second photo chosen while the first is still uploading does not forget the stored one', () => {
    // Bug caught: the first upload had taken the stored photo out of the form, so the second choice remembered an empty
    // form. When the second file did not arrive either, nothing was put back and the next save removed the photo.
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('first.jpg')
    page.start()
    page.choose('too-large.jpg')
    page.stop()
    page.fail()

    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('a photo taken out on purpose is not put back when the next file does not arrive', () => {
    // The guard above must not bring back what the person removed: nothing is on its way when the next file is chosen.
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('first.jpg')
    page.start()
    page.arrive()
    page.box.state = {}
    page.choose('too-large.jpg')
    page.fail()

    assert.deepEqual({ ...page.box.state }, {})
})

test('another photo chosen during that half minute takes the place of the stored one', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' }, isSlow: true })
    page.choose('too-large.jpg')
    const removal = page.takeOut('one')
    page.fail()
    page.wait(1)

    page.choose('new.jpg')
    page.start()
    page.wait(600)
    assert.equal(removal.isCancelled, false)

    page.box.state = {}
    page.wait(1)
    page.arrive()
    assert.deepEqual({ ...page.box.state }, { two: 'new.jpg' })
    assert.equal(page.press(), true)
})

test('one call that cannot be stopped does not keep the stored photo from coming back', () => {
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg')
    page.start()
    const start = page.ask('_startUpload', ['photo.one', []])
    start.message.cancel = () => {
        throw new Error('Not now')
    }

    page.minute()
    assert.equal(page.problems.length, 1)
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.deepEqual(page.said, ['Not uploaded'])
    assert.equal(page.press(), true)
})

test('a photo that did arrive is not called lost when its end is told late', () => {
    const page = pageEditor()
    page.start()
    page.finishQuietly({ two: 'new.jpg' })

    page.minute()
    assert.deepEqual(page.said, [])
    assert.equal(page.press(), true)
    assert.deepEqual({ ...page.box.state }, { two: 'new.jpg' })
})

test('the stored photo comes back when its cropped copy does not arrive', () => {
    // Bug caught: the picture editor sends its copy without a choice, so nothing had remembered the photo.
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    const removal = page.takeOut('one')
    page.box.state = {}
    removal.finish()
    page.start()
    page.fail()

    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.deepEqual(page.said, ['Not uploaded'])
})

test('the upload that waits behind the request that takes the photo out does not leave when both are given up', () => {
    // Bug caught: cancelling the first gave the second its turn, and that one was cancelled before it had left. Livewire
    // took its message for an open one from then on, and every later call of the page waited behind it: Publish did
    // nothing until the page was loaded again.
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg')
    page.start()
    const removal = page.takeOut('one')
    const start = page.ask('_startUpload', ['photo.one', []], {
        behind: removal,
    })

    page.minute()
    assert.equal(removal.isCancelled, true)
    assert.equal(start.isCancelled, true)
    assert.equal(start.isSent, false)
    assert.deepEqual(page.stuck, [])
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})

test('a call whose turn came a moment before the wait ran out is cancelled once it has left', () => {
    // Bug caught: its message was cancelled before it left, with the same end.
    const page = pageEditor({ stored: { one: 'old.jpg' } })
    page.choose('new.jpg')
    page.start()
    const removal = page.takeOut('one', { isQueued: true })
    removal.fire()

    page.minute()
    assert.deepEqual(page.stuck, [])
    assert.equal(removal.isCancelled, false)

    removal.leave()
    assert.equal(removal.isCancelled, true)
    assert.deepEqual(page.stuck, [])
    assert.deepEqual({ ...page.box.state }, { one: 'old.jpg' })
    assert.equal(page.press(), true)
})
