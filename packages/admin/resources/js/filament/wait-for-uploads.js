// Filament holds the submit button inside a form until its files have arrived. The page editor's buttons stand in the
// header, outside the form, and Filament tells only the form about an upload. So a page could be published while its
// photo was still on its way, and the photo was lost. The buttons with this attribute wait, and it holds what they say.
const WAITS = 'data-capell-waits-for-uploads'
const FAILED = 'data-capell-upload-failed'
// An upload without any progress for a minute is given up. A line that died does not say so by itself.
const SILENCE = 60000
// Once the whole file is handed over, nothing tells how far the server is. It has five minutes to answer.
const ANSWER = 300000
// A stored file that is on its way out of the form is looked for every 50 milliseconds, for half a minute at most.
const LOOKS = 600
// Without a request that takes it out, a box that refused a file keeps its stored one. Half a second shows that.
const QUIET_LOOKS = 10
// FilePond's numbers for a file that is being sent, and for one that waits for its turn.
const ON_ITS_WAY = [3, 9]
// What takes the file that an upload replaces out of the form.
const REMOVALS = ['deleteUploadedFile', 'removeUploadedFile']
// That, and what the upload itself asks of the server.
const UPLOAD_CALLS = [
    ...REMOVALS,
    '_startUpload',
    '_finishUpload',
    '_uploadErrored',
    '_removeUpload',
    'getUploadedFileAttachmentTemporaryUrl',
]
// The ones that are asked once the server has the whole file.
const AFTER_THE_FILE = [
    '_finishUpload',
    'getUploadedFileAttachmentTemporaryUrl',
]

const say = (words, kind) => {
    if (words && window.FilamentNotification)
        new window.FilamentNotification().title(words)[kind]().send()
}
const filesOnTheirWay = (box) =>
    (box?.pond?.getFiles?.() ?? []).filter(({ status }) =>
        ON_ITS_WAY.includes(status),
    )
const holdsFile = (box) => Object.keys(box?.state ?? {}).length > 0
// One that cannot be stopped keeps neither the others going nor the stored photo from coming back.
const stopEach = (things, stop) => {
    for (const thing of [...things]) {
        try {
            stop(thing)
        } catch (error) {
            console.error(error)
        }
    }
}

export function waitForUploads(root = document) {
    let forms = []
    let silence = null
    const kept = new WeakMap()
    const givenUp = new WeakSet()
    // The calls of uploads that have no answer yet, the files that were handed over whole and have none, and the uploads
    // that Livewire was asked for.
    const calls = new Map()
    // The calls that have left in a request, and the ones that are to be cancelled the moment they leave.
    const left = new WeakSet()
    const doomed = new WeakSet()
    const handedOver = new Set()
    const uploads = new Map()
    const button = () => root.querySelector(`[${WAITS}]`)
    // A form that has left the page takes its uploads with it.
    const isUploading = () => {
        forms = forms.filter((form) => form.isConnected)

        return forms.length > 0
    }
    const show = () =>
        root.documentElement.toggleAttribute(
            'data-capell-uploading',
            isUploading(),
        )
    // Livewire holds the next save until a call is answered. A late answer would also take the stored file out of the
    // form just before that save. Without an answer, the form stays as it is.
    const drop = (call) => {
        calls.delete(call)

        if (!call.message) call.cancel()
        // Livewire takes a message that was cancelled before it left for an open one when its turn comes, and nothing
        // ends it then: every later call of the page would wait behind it for good. So it is cancelled as it leaves.
        else if (left.has(call)) call.message.cancel()
        else doomed.add(call)
    }
    // A call that waits for its turn behind another request is sent even after it was cancelled, and the end of one
    // call lets the next in line go. So none of them may leave any more before the first is cancelled.
    const dropAll = (those) => {
        const all = [...those]

        for (const call of all) call.fire = () => {}

        stopEach(all, drop)
    }
    const dropRemovals = (stored) =>
        dropAll(
            [...calls.keys()].filter(
                (call) => calls.get(call).fileKey in stored,
            ),
        )
    const giveUp = () => {
        if (!isUploading()) return

        const stuck = new Set(forms)
        forms = []

        const boxes = [...stuck]
            .flatMap((form) => [...form.querySelectorAll('.filepond--root')])
            .map((file) => [file, filesOnTheirWay(window.Alpine?.$data(file))])
            .filter(([, files]) => files.length > 0)
        const sent = [...uploads]
        // In a hidden tab the end of an upload can be told late. Then nothing is left to stop, and the file is there.
        const isStopped = calls.size + sent.length + boxes.length > 0

        dropAll(calls.keys())

        for (const [file, files] of boxes) {
            givenUp.add(file)
            stopEach(files, (item) => item.abortProcessing())
            kept.get(file)?.putBack(LOOKS)
        }

        // A text box has no cross to stop an upload with, and it stays locked until the upload ends.
        stopEach(sent, ([name, component]) =>
            component.$wire.cancelUpload(name),
        )

        uploads.clear()
        handedOver.clear()
        show()

        const words = isStopped ? button()?.getAttribute(FAILED) : null

        say(words, 'danger')

        // Whoever follows the form learns whether the page has said it, so that it is said once.
        for (const form of stuck)
            form.dispatchEvent(
                new CustomEvent('capell-upload-given-up', {
                    bubbles: true,
                    detail: {
                        said: Boolean(words && window.FilamentNotification),
                    },
                }),
            )
    }
    const isWithServer = () =>
        handedOver.size > 0 ||
        [...calls.values()].some(({ name }) => AFTER_THE_FILE.includes(name))
    // Each sign of life starts the wait anew. One clock serves the page, so the longer wait of one upload holds for all.
    const moved = () => {
        clearTimeout(silence)
        silence = isUploading()
            ? setTimeout(giveUp, isWithServer() ? ANSWER : SILENCE)
            : null
    }
    const begin = (form) => {
        forms.push(form)
        show()
        moved()
    }
    const end = (form) => {
        const position = forms.indexOf(form)

        if (position !== -1) forms.splice(position, 1)
        show()
        moved()
    }
    const followed = new WeakSet()

    root.addEventListener(
        'form-processing-started',
        ({ target: form }) => {
            if (!followed.has(form)) {
                followed.add(form)
                form.addEventListener('form-processing-finished', () =>
                    end(form),
                )
            }

            begin(form)
        },
        true,
    )

    // A photo that is made smaller first is on its way too. The one who does it says until when.
    root.addEventListener(
        'capell-photo-fitting',
        ({ target: form, detail }) => {
            begin(form)
            detail.until.then(() => end(form))
        },
        true,
    )

    root.addEventListener(
        'click',
        (event) => {
            const pressed = event.target.closest?.(`[${WAITS}]`)

            if (!pressed || !isUploading()) return

            event.preventDefault()
            event.stopImmediatePropagation()
            say(pressed.getAttribute(WAITS), 'info')
        },
        true,
    )

    // Choosing another file takes the stored one out of the form first. If the new one does not arrive, the next save
    // would remove the picture that was there. So it is put back.
    const keepStored = ({ target }) => {
        const file = target.closest?.('.filepond--root')
        const form = file?.closest('form')
        const box = form ? window.Alpine?.$data(file) : null

        if (!box?.pond || box.pond.allowMultiple || !button()) return

        const stored = holdsFile(box)
            ? JSON.parse(JSON.stringify(box.state))
            : null

        if (kept.has(file)) {
            // A box that is sending a file has let go of its stored one already. What was remembered when that file was
            // chosen stays, so that it comes back when neither file arrives.
            if (stored || filesOnTheirWay(box).length === 0)
                kept.get(file).stored = stored

            return
        }

        let isPutBack = false
        const known = {
            stored,
            // The request that takes the stored file out may still be under way, on a slow line for many seconds. The
            // buttons wait for its answer.
            putBack(attempt = 0, quiet = 0) {
                // Another file was chosen meanwhile, and the stored one has to make room for it.
                const isReplaced =
                    attempt > 0 &&
                    attempt < LOOKS &&
                    filesOnTheirWay(box).length > 0

                const isTakenOut =
                    !known.isRefused ||
                    [...calls.values()].some(
                        ({ fileKey }) => fileKey in (known.stored ?? {}),
                    )

                if (
                    known.stored &&
                    !isReplaced &&
                    holdsFile(box) &&
                    attempt < LOOKS &&
                    quiet < QUIET_LOOKS
                ) {
                    setTimeout(
                        () =>
                            known.putBack(
                                attempt + 1,
                                isTakenOut ? 0 : quiet + 1,
                            ),
                        50,
                    )

                    return
                }

                if (known.stored && !isReplaced) {
                    // Still no answer: the buttons work again, so that request must not take the file out any more.
                    if (holdsFile(box)) dropRemovals(known.stored)
                    else box.state = known.stored

                    isPutBack = true
                }

                end(form)
            },
        }
        // A file that does not arrive and an upload that is stopped half-way both leave the form without the stored file.
        const keep = (words, isRefused = false) => {
            known.isRefused = isRefused
            begin(form)
            say(words, 'danger')
            known.putBack()
        }

        kept.set(file, known)

        // "Try again" sends the same file once more, and it takes the place of the one that was put back.
        box.pond.on('processfilestart', () => {
            if (isPutBack) box.state = {}

            isPutBack = false
            givenUp.delete(file)
        })
        // A picture that is too large was refused with words of its own.
        box.pond.on('error', (error) =>
            error?.isSaid
                ? keep(null, true)
                : keep(button()?.getAttribute(FAILED)),
        )
        // What was given up has been put back and mentioned already.
        box.pond.on(
            'processfileabort',
            () => givenUp.delete(file) || keep(null),
        )
    }

    root.addEventListener('change', keepStored, true)
    root.addEventListener('drop', keepStored, true)
    // A pasted file reaches a box without either of those, and the paste may be made anywhere on the page.
    root.addEventListener(
        'paste',
        ({ clipboardData }) => {
            if (!clipboardData?.files?.length) return

            for (const file of root.querySelectorAll('.filepond--root')) {
                // A box that is sending a file has let go of its stored one already.
                if (filesOnTheirWay(window.Alpine?.$data(file)).length === 0)
                    keepStored({ target: file })
            }
        },
        true,
    )

    // A form whose own button waits, like a panel beside the page, puts its stored file back itself. Only this script
    // knows the request that is still to take that file out, so the form says here that it must not do so any more.
    root.addEventListener('capell-keep-stored-files', ({ detail }) => {
        const files = detail?.files

        // Anything but a box's own list of stored files names no request.
        if (files !== null && typeof files === 'object') dropRemovals(files)
    })

    // Livewire sends the file itself with an XMLHttpRequest and tells only the box how far it is. A text box shows
    // nothing of it, so the request is asked.
    const sender = window.XMLHttpRequest?.prototype

    if (sender) {
        const { send } = sender

        sender.send = function (body) {
            if (
                isUploading() &&
                (body instanceof window.FormData || body instanceof window.Blob)
            ) {
                this.upload.addEventListener('progress', moved)
                this.upload.addEventListener('load', () => {
                    handedOver.add(this)
                    moved()
                })
                this.addEventListener('loadend', () => {
                    handedOver.delete(this)
                    moved()
                })
            }

            return send.apply(this, arguments)
        }
    }

    // The steps before and after the file itself are calls of the component. A call is known from the moment it is made,
    // also while it waits for its turn behind another request.
    return (livewire) => {
        if (typeof livewire?.interceptAction !== 'function') return

        livewire.interceptAction(({ action: call, onFinish, onSend }) => {
            const [first, method, details] = call.params ?? []
            const name =
                call.name === 'callSchemaComponentMethod' ? method : call.name

            if (!UPLOAD_CALLS.includes(name)) return

            if (name === '_startUpload') uploads.set(first, call.component)

            // The picture editor of a box sends its copy without a choice, a drop or a paste. It takes the stored photo
            // out first, as they all do, and here the box still holds it.
            if (REMOVALS.includes(name))
                for (const file of root.querySelectorAll('.filepond--root'))
                    if (
                        details?.fileKey in
                        (window.Alpine?.$data(file)?.state ?? {})
                    )
                        keepStored({ target: file })

            calls.set(call, { name, fileKey: details?.fileKey })
            moved()

            onSend(() => {
                left.add(call)

                if (doomed.has(call)) call.message?.cancel()
            })

            onFinish(() => {
                calls.delete(call)

                if (['_finishUpload', '_uploadErrored'].includes(name))
                    uploads.delete(first)

                moved()
            })
        })
    }
}
