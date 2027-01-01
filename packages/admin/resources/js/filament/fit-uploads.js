// Filament's upload box refuses a photo that is too large before it does anything else with it. Here the photo is made
// smaller first, in every upload box, and whoever still cannot use a picture reads what to do about it.
import { fitPhoto, megabytes } from '../components/fit-photo.js'

const WORDS = 'data-capell-picture-too-large'
const limitOf = (bytes) =>
    megabytes(Math.max(Math.floor(bytes / 100000), 1) * 100000)
// A file that somebody chose. A stored one comes back from the server as something else, and is left alone.
const isChosenPicture = (file) =>
    file instanceof File && file.type.startsWith('image/')

// FilePond's numbers for a file that somebody added, and for one that is not being sent yet: new, loaded, loading and in line.
const ADDED = 1
const NOT_SENT_YET = [1, 2, 7, 9]
// A box that never sends its file does not hold the page for good.
const LONGEST = 60000
const filesIn = (box) => window.Alpine?.$data(box)?.pond?.getFiles() ?? []

/**
 * The page's own buttons wait for a file from the moment it is chosen. From when it is sent, Filament tells the form
 * itself. A save in between would leave the photo behind.
 */
function holdUntilSent(box) {
    const form = box?.closest('form')

    form?.dispatchEvent(
        new CustomEvent('capell-photo-fitting', {
            detail: {
                until: new Promise((resolve) => {
                    const look = (waited) =>
                        setTimeout(
                            () =>
                                waited < LONGEST &&
                                filesIn(box).some(
                                    ({ origin, status }) =>
                                        origin === ADDED &&
                                        NOT_SENT_YET.includes(status),
                                )
                                    ? look(waited + 100)
                                    : resolve(),
                            // The box takes a moment to see the file at all.
                            waited ? 100 : 500,
                        )

                    look(0)
                }),
            },
        }),
    )
}

/** A form with a button of its own waits as well, while the photo is made smaller. */
function holdForm(file) {
    const box = [...document.querySelectorAll('.filepond--root')].find((one) =>
        filesIn(one).some(({ source }) => source === file),
    )
    // The box can be taken away meanwhile, and its form still has to hear that the wait is over.
    const form = box?.closest('form')
    const tell = (name) =>
        form?.dispatchEvent(new CustomEvent(name, { detail: {} }))

    tell('form-processing-started')
    holdUntilSent(box)

    return () => tell('form-processing-finished')
}

function refuse(file, maxBytes) {
    const words = document
        .querySelector(`[${WORDS}]`)
        ?.getAttribute(WORDS)
        ?.replace(':file', () => file.name)
        .replace(':size', megabytes(file.size))
        .replace(':limit', limitOf(maxBytes))
    const isSaid = Boolean(words && window.FilamentNotification)

    // The line in the box itself is cut off on a phone.
    if (isSaid)
        new window.FilamentNotification()
            .title(words)
            .danger()
            .duration(15000)
            .send()

    return isSaid
}

export async function fitChosen(file, { query }, fit = fitPhoto) {
    const maxBytes = query('GET_MAX_FILE_SIZE')

    if (!isChosenPicture(file) || !maxBytes || file.size <= maxBytes)
        return file

    const letGo = holdForm(file)

    try {
        const fitted = await fit(file, {
            maxBytes,
            types: query('GET_ACCEPTED_FILE_TYPES') ?? [],
        })

        if (fitted.size <= maxBytes) return fitted

        const isSaid = refuse(file, maxBytes)

        throw {
            status: {
                main: query('GET_LABEL_MAX_FILE_SIZE_EXCEEDED'),
                sub: '',
                isSaid,
            },
        }
    } finally {
        letGo()
    }
}

/** Filament brings its upload box only when a screen has one, so this waits for it. */
export function fitUploads(target = window) {
    const teach = (pond) => {
        pond.registerPlugin(({ addFilter }) => {
            addFilter('LOAD_FILE', fitChosen)

            return { options: {} }
        })
        // The box's own check would refuse the photo before it is made smaller.
        pond.setOptions({
            fileValidateSizeFilter: (file) => !isChosenPicture(file),
        })
    }
    const chosen = ({ target: element }) =>
        holdUntilSent(element?.closest?.('.filepond--root'))

    for (const name of ['change', 'drop'])
        target.document?.addEventListener(name, chosen, true)

    let pond = target.FilePond

    if (pond) return teach(pond)

    Object.defineProperty(target, 'FilePond', {
        configurable: true,
        enumerable: true,
        get: () => pond,
        set(value) {
            const isNew = value && value !== pond

            pond = value

            if (isNew) teach(pond)
        },
    })
}
