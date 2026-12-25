// Filament holds the submit button inside a form until its files have arrived. The page editor's buttons stand in the
// header, outside the form, and Filament tells only the form about an upload. So a page could be published while its
// photo was still on its way, and the photo was lost. The buttons with this attribute wait, and it holds what they say.
const WAITS = 'data-capell-waits-for-uploads'
const FAILED = 'data-capell-upload-failed'

const say = (words, kind) => {
    if (words && window.FilamentNotification)
        new window.FilamentNotification().title(words)[kind]().send()
}

export function waitForUploads(root = document) {
    let forms = []
    const kept = new WeakMap()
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
    const begin = (form) => {
        forms.push(form)
        show()
    }
    const end = (form) => {
        const position = forms.indexOf(form)

        if (position !== -1) forms.splice(position, 1)
        show()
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
        const isFollowed = kept.has(file)
        let isPutBack = false

        kept.set(
            file,
            holdsFile() ? JSON.parse(JSON.stringify(box.state)) : null,
        )

        if (isFollowed) return

        // "Try again" sends the same file once more, and it takes the place of the one that was put back.
        box.pond.on('processfilestart', () => {
            if (isPutBack) box.state = {}

            isPutBack = false
        })
        box.pond.on('error', () => {
            const stored = kept.get(file)
            // The request that takes the stored file out may still be under way, so the buttons wait for its answer.
            const putBack = (attempt = 0) => {
                if (stored && holdsFile() && attempt < 40) {
                    setTimeout(() => putBack(attempt + 1), 50)

                    return
                }

                if (stored && !holdsFile()) {
                    box.state = stored
                    isPutBack = true
                }

                end(form)
            }

            begin(form)
            say(button()?.getAttribute(FAILED), 'danger')
            putBack()
        })
    }

    root.addEventListener('change', keepStored, true)
    root.addEventListener('drop', keepStored, true)
}
