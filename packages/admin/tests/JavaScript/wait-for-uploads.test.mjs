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
function pageEditor({ stored = null, allowMultiple = false } = {}) {
    const heard = {}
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
    }
    const file = { closest: (query) => (query === 'form' ? form : file) }
    const box = {
        state: stored ? { ...stored } : {},
        pond: {
            allowMultiple,
            on: (name, answer) => (pondHeard[name] = answer),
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
    const window = {
        FilamentNotification,
        Alpine: { $data: () => box },
    }

    vm.runInNewContext(published, {
        window,
        setTimeout: (callback) => callback(),
        document: {
            addEventListener: (name, answer) => (heard[name] = answer),
            querySelector: () => publish,
            documentElement: {
                toggleAttribute: (name, on) =>
                    on ? attributes.add(name) : attributes.delete(name),
            },
        },
    })

    return {
        box,
        form,
        said,
        looksHeld: () => attributes.has('data-capell-uploading'),
        choose(name) {
            heard.change({ target: file })
            // Filament takes the stored file out first.
            box.state = {}
            pondHeard.processfilestart?.()
            this.chosen = name
        },
        start: () => heard['form-processing-started']({ target: form }),
        arrive() {
            box.state = { two: this.chosen }
            formHeard['form-processing-finished']()
        },
        fail() {
            pondHeard.error()
            formHeard['form-processing-finished']?.()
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
