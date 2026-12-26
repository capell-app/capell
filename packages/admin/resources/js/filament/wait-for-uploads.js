// Filament holds the submit button inside a form until its files have arrived. The page editor's buttons stand in the
// header, outside the form, and Filament tells only the form about an upload. So a page could be published while its
// photo was still on its way, and the photo was lost. The buttons with this attribute wait, and it holds what they say.
const WAITS = 'data-capell-waits-for-uploads'
const FAILED = 'data-capell-upload-failed'
// An upload without any progress for a minute is given up. A line that died does not say so by itself.
const SILENCE = 60000
// A stored file that is on its way out of the form is looked for every 50 milliseconds, for half a minute at most.
const LOOKS = 600
// FilePond's numbers for a file that is being sent, and for one that waits for its turn.
const ON_ITS_WAY = [3, 9]
// What an upload asks of the server, and what takes the file that it replaces out of the form.
const UPLOAD_CALLS = [
    '_startUpload',
    '_finishUpload',
    '_uploadErrored',
    '_removeUpload',
    'deleteUploadedFile',
    'removeUploadedFile',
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

export function waitForUploads(root = document) {
    let forms = []
    let silence = null
    const kept = new WeakMap()
    const givenUp = new WeakSet()
    // The requests of uploads that have no answer yet, and the uploads that Livewire was asked for.
    const requests = new Set()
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
    const giveUp = () => {
        if (!isUploading()) return

        const stuck = new Set(forms)
        forms = []

        // Livewire holds the next save until these are answered. A late answer would also take the stored file out of
        // the form just before that save. Without an answer, the form stays as it is.
        for (const message of [...requests]) message.cancel()

        requests.clear()

        for (const form of stuck) {
            for (const file of form.querySelectorAll('.filepond--root')) {
                const files = filesOnTheirWay(window.Alpine?.$data(file))

                if (files.length === 0) continue

                givenUp.add(file)
                files.forEach((item) => item.abortProcessing())
                kept.get(file)?.putBack(LOOKS)
            }
        }

        // A text box has no cross to stop an upload with, and it stays locked until the upload ends.
        for (const [name, component] of [...uploads])
            component.$wire.cancelUpload(name)

        uploads.clear()
        show()
        say(button()?.getAttribute(FAILED), 'danger')

        for (const form of stuck)
            form.dispatchEvent(
                new CustomEvent('capell-upload-given-up', { bubbles: true }),
            )
    }
    // Each sign of life starts the minute anew.
    const moved = () => {
        clearTimeout(silence)
        silence = isUploading() ? setTimeout(giveUp, SILENCE) : null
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

        const holdsFile = () => Object.keys(box.state ?? {}).length > 0
        const stored = holdsFile()
            ? JSON.parse(JSON.stringify(box.state))
            : null

        if (kept.has(file)) {
            kept.get(file).stored = stored

            return
        }

        let isPutBack = false
        const known = {
            stored,
            // The request that takes the stored file out may still be under way, on a slow line for many seconds. The
            // buttons wait for its answer.
            putBack(attempt = 0) {
                if (known.stored && holdsFile() && attempt < LOOKS) {
                    setTimeout(() => known.putBack(attempt + 1), 50)

                    return
                }

                if (known.stored) {
                    if (!holdsFile()) box.state = known.stored

                    isPutBack = true
                }

                end(form)
            },
        }
        // A file that does not arrive and an upload that is stopped half-way both leave the form without the stored file.
        const keep = (words) => {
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
        box.pond.on('error', () => keep(button()?.getAttribute(FAILED)))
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
                this.addEventListener('loadend', moved)
            }

            return send.apply(this, arguments)
        }
    }

    // The steps before and after the file itself are requests of the component.
    return (livewire) => {
        if (typeof livewire?.interceptMessage !== 'function') return

        livewire.interceptMessage(({ message, onFinish }) => {
            const calls = [...message.actions].map(({ name, params }) => ({
                name: name === 'callSchemaComponentMethod' ? params?.[1] : name,
                upload: params?.[0],
            }))

            if (!calls.some(({ name }) => UPLOAD_CALLS.includes(name))) return

            for (const { name, upload } of calls)
                if (name === '_startUpload')
                    uploads.set(upload, message.component)

            requests.add(message)
            moved()

            onFinish(() => {
                requests.delete(message)

                for (const { name, upload } of calls)
                    if (['_finishUpload', '_uploadErrored'].includes(name))
                        uploads.delete(upload)

                moved()
            })
        })
    }
}
