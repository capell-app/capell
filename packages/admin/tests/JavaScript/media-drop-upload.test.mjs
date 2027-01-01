import assert from 'node:assert/strict'
import test from 'node:test'
import capellMediaDropUpload from '../../resources/js/components/media-drop-upload.js'

function fixture(
    t,
    { openModal = false, uploadFails = false, ...settings } = {},
) {
    const previousDocument = globalThis.document
    globalThis.document = {
        querySelector: (selector) =>
            openModal && selector.includes('.fi-modal-open') ? {} : null,
    }
    t.after(() => {
        globalThis.document = previousDocument
    })

    const calls = []
    const component = Object.assign(capellMediaDropUpload(settings), {
        $wire: {
            uploadMultiple: (name, files, done, failed) => {
                calls.push({ name, files })
                uploadFails ? failed() : done()
            },
            reportFailedDrop: () => calls.push({ name: 'reportFailedDrop' }),
            uploadDroppedFiles: () => {
                calls.push({ name: 'uploadDroppedFiles' })

                return Promise.resolve()
            },
        },
    })

    return { component, calls }
}

function dropEvent(insideSelector = null) {
    const event = {
        prevented: false,
        dataTransfer: { types: ['Files'], files: [{ name: 'beach.jpg' }] },
        target: {
            closest: (selector) =>
                insideSelector !== null && selector.includes(insideSelector)
                    ? {}
                    : null,
        },
        preventDefault() {
            this.prevented = true
        },
    }

    return event
}

test('uploads files dropped on the page to the current site', async (t) => {
    const { component, calls } = fixture(t)
    const event = dropEvent()

    await component.drop(event)

    assert.equal(event.prevented, true)
    assert.deepEqual(
        calls.map((call) => call.name),
        ['droppedFiles', 'uploadDroppedFiles'],
    )
})

test('sends a large photo after it was made smaller', async (t) => {
    const smaller = { name: 'beach.jpg', size: 1 }
    const { component, calls } = fixture(t, {
        maxBytes: 2000,
        fit: async (files, limits) =>
            files[0].name === 'beach.jpg' && limits.maxBytes === 2000
                ? [smaller]
                : files,
    })

    await component.drop(dropEvent())

    assert.deepEqual(calls[0], { name: 'droppedFiles', files: [smaller] })
})

test('says so when dropped files do not arrive, and takes the next drop', async (t) => {
    const { component, calls } = fixture(t, { uploadFails: true })

    await component.drop(dropEvent())

    assert.deepEqual(
        calls.map((call) => call.name),
        ['droppedFiles', 'reportFailedDrop'],
    )
    assert.equal(component.uploading, false)
})

for (const [label, selector] of [
    ['an upload window', '.fi-modal'],
    ['a file field', '.filepond--root'],
]) {
    test(`leaves files dropped into ${label} to that field`, (t) => {
        const { component, calls } = fixture(t)
        const event = dropEvent(selector)

        component.dragOver(event)
        component.drop(event)

        assert.equal(event.prevented, false)
        assert.equal(component.dragging, false)
        assert.deepEqual(calls, [])
    })
}

test('hides the overlay and ignores drops while a window is open', (t) => {
    const { component, calls } = fixture(t, { openModal: true })
    const event = dropEvent()

    component.dragOver(event)
    component.drop(event)

    assert.equal(component.dragging, false)
    assert.equal(event.prevented, false)
    assert.deepEqual(calls, [])
})

test('shows the overlay when files are dragged over the page', (t) => {
    const { component } = fixture(t)
    const event = dropEvent()

    component.dragOver(event)

    assert.equal(component.dragging, true)
    assert.equal(event.prevented, true)
})
